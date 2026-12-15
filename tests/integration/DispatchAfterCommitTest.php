<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Ekumanov\ClaudeReply\Job\GenerateReplyJob;
use Ekumanov\ClaudeReply\Listener\HandleMention;
use Ekumanov\ClaudeReply\ReplyLog;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\User\User;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Queue\NullQueue;

/**
 * A new discussion's first post is saved inside core's transaction: the job
 * must not reach a worker before the audit row is committed, must not be sent
 * at all if the transaction rolls back, and a queue that throws must not leave
 * a pending row eating quota (Codex review C2).
 */
class DispatchAfterCommitTest extends ClaudeReplyTestCase
{
    /**
     * flarum/testing runs every afterCommit callback inline (its manager
     * ignores the transaction each test is wrapped in), so deferral cannot be
     * seen. This manager treats that wrapper as the root instead: callbacks
     * wait for a nested transaction to commit and are dropped on rollback,
     * as they would be in production.
     */
    private function useRealAfterCommit(): void
    {
        $this->database()->setTransactionManager(new class extends DatabaseTransactionsManager {
            public function afterCommitCallbacksShouldBeExecuted($level)
            {
                return $level <= 1;
            }
        });
    }

    private function listener(NullQueue $queue): HandleMention
    {
        return $this->app()->getContainer()->make(HandleMention::class, ['queue' => $queue]);
    }

    private function recordingQueue(bool $throws = false): NullQueue
    {
        return new class($throws) extends NullQueue {
            public array $pushed = [];

            public function __construct(private bool $throws)
            {
            }

            public function push($job, $data = '', $queue = null)
            {
                if ($this->throws) {
                    throw new \RuntimeException('redis is down');
                }
                $this->pushed[] = $job;
            }
        };
    }

    private function posted(): Posted
    {
        return new Posted(CommentPost::find(1), User::find(self::MEMBER));
    }

    public function test_outside_a_transaction_the_job_is_pushed_at_once(): void
    {
        $queue = $this->recordingQueue();
        $this->listener($queue)->handle($this->posted());

        $this->assertCount(1, $queue->pushed);
        $this->assertInstanceOf(GenerateReplyJob::class, $queue->pushed[0]);
        $this->assertSame(ReplyLog::STATUS_PENDING, ReplyLog::find($queue->pushed[0]->logId)->status);
    }

    public function test_inside_a_transaction_the_job_waits_for_the_commit(): void
    {
        $queue = $this->recordingQueue();
        $listener = $this->listener($queue);
        $this->useRealAfterCommit();
        $db = $this->database();

        $db->transaction(function () use ($listener, $queue) {
            $listener->handle($this->posted());
            $this->assertCount(0, $queue->pushed, 'nothing reaches a worker before the commit');
        });

        $this->assertCount(1, $queue->pushed);
    }

    public function test_a_rolled_back_transaction_sends_nothing_and_leaves_no_row(): void
    {
        $queue = $this->recordingQueue();
        $listener = $this->listener($queue);
        $this->useRealAfterCommit();
        $db = $this->database();

        try {
            $db->transaction(function () use ($listener) {
                $listener->handle($this->posted());
                throw new \RuntimeException('discussion creation failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertCount(0, $queue->pushed);
        $this->assertSame(0, ReplyLog::query()->count());
    }

    public function test_a_failed_push_marks_the_row_failed_without_usage(): void
    {
        $this->listener($this->recordingQueue(throws: true))->handle($this->posted());

        $row = ReplyLog::query()->firstOrFail();
        $this->assertSame(ReplyLog::STATUS_FAILED, $row->status);
        $this->assertNull($row->input_tokens);
        $this->assertStringContainsString('could not queue', $row->error);
    }
}
