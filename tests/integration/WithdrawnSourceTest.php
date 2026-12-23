<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Ekumanov\ClaudeReply\Anthropic\ClaudeClient;
use Ekumanov\ClaudeReply\Anthropic\ReplyResult;
use Ekumanov\ClaudeReply\Anthropic\SystemPrompt;
use Ekumanov\ClaudeReply\Context\Attachments;
use Ekumanov\ClaudeReply\Job\GenerateReplyJob;
use Ekumanov\ClaudeReply\ReplyLog;
use Ekumanov\ClaudeReply\Search\ForumTools;
use Ekumanov\ClaudeReply\Settings\ApiKey;
use Ekumanov\ClaudeReply\Settings\SettingsRepository;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The job works from posts it read at the start, for up to minutes. One that a
 * moderator hides, moves or deletes meanwhile (not only the one that mentioned
 * the bot) must not have its files sent or its text answered in public.
 */
class WithdrawnSourceTest extends ClaudeReplyTestCase
{
    private const SOURCE = 42;

    /**
     * Run the whole job with a stand-in for the API.
     *
     * @param array<string, callable> $during what happens on the forum while
     *                                        'count', 'fit' or 'reply' runs
     */
    private function runJob(array $during = []): array
    {
        $container = $this->app()->getContainer();
        $db = $this->database();

        // #1 and #2 are ordinary posts; the trigger, which quotes neither, is #3.
        $db->table('posts')->where('id', 1)->update(['number' => 3]);
        $post = fn (int $id, int $number) => [
            'id' => $id, 'discussion_id' => 1, 'number' => $number, 'user_id' => self::MEMBER, 'type' => 'comment',
            'content' => "<t><p>Post $number</p></t>", 'created_at' => '2026-01-01 09:0'.$number.':00', 'is_private' => 0,
        ];
        $db->table('posts')->insert([$post(41, 1), $post(self::SOURCE, 2)]);
        $db->table('discussions')->where('id', 1)->update(['first_post_id' => 41, 'last_post_number' => 3, 'comment_count' => 3]);

        $claude = new class($container->make(ApiKey::class), $container->make(SettingsRepository::class), $container->make(SystemPrompt::class), $container->make(ForumTools::class)) extends ClaudeClient {
            public array $during = [];
            public array $calls = [];
            public array $deadlines = [];

            private function step(string $name, ?float $deadline): void
            {
                $this->calls[] = $name;
                $this->deadlines[$name] = $deadline;
                ($this->during[$name] ?? fn () => null)();
            }

            public function countTokens(string $forumTitle, string $botName, string $context, ?Attachments $attachments = null, ?float $deadline = null): int
            {
                $this->step('count', $deadline);

                return 100;
            }

            public function fitAttachments(Attachments $attachments, string $forumTitle, string $botName, string $context, int $baseTokens, int $budget, ?float $jobDeadline = null): Attachments
            {
                $this->step('fit', $jobDeadline);

                return $attachments;
            }

            public function reply(string $forumTitle, string $botName, string $context, int $discussionId, ?Attachments $attachments = null, ?float $jobDeadline = null): ReplyResult
            {
                $this->step('reply', $jobDeadline);

                return new ReplyResult(
                    text: 'An answer.', model: 'test', stopReason: 'end_turn', apiCalls: 1, inputTokens: 10, outputTokens: 5,
                    cacheReadInputTokens: 0, cacheCreationInputTokens: 0, webSearchRequests: 0, forumSearches: 0, fileIds: [],
                );
            }
        };
        $claude->during = $during;
        $container->instance(ClaudeClient::class, $claude);

        $row = $this->pendingRow();
        $before = $db->table('posts')->where('user_id', self::BOT)->count();
        $container->call([new GenerateReplyJob($row->id), 'handle']);

        return [
            ReplyLog::find($row->id),
            $claude,
            $db->table('posts')->where('user_id', self::BOT)->count() - $before,
        ];
    }

    private function withdraw(string $how): void
    {
        $source = $this->database()->table('posts')->where('id', self::SOURCE);

        match ($how) {
            'hidden' => $source->update(['hidden_at' => '2026-01-02 10:00:00']),
            'private' => $source->update(['is_private' => 1]),
            'moved' => $source->update(['discussion_id' => 2, 'number' => 7]),
            'deleted' => $source->delete(),
        };
    }

    public static function ways(): array
    {
        return ['hidden' => ['hidden'], 'private' => ['private'], 'moved' => ['moved'], 'deleted' => ['deleted']];
    }

    public function test_an_undisturbed_reply_is_posted_and_every_step_shares_one_deadline(): void
    {
        $start = microtime(true);
        [$row, $claude, $posted] = $this->runJob();

        $this->assertSame([ReplyLog::STATUS_POSTED, null, 1], [$row->status, $row->error, $posted]);
        $this->assertSame(['count', 'fit', 'reply'], $claude->calls);
        $this->assertCount(1, array_unique($claude->deadlines));
        // Room for the full 600s sandbox turn, and for the publish before 720s.
        $this->assertGreaterThan($start + 600, $claude->deadlines['reply']);
        $this->assertLessThan($start + 690, $claude->deadlines['reply']);
    }

    #[DataProvider('ways')]
    public function test_a_post_withdrawn_before_its_files_are_sent_stops_the_job(string $how): void
    {
        [$row, $claude, $posted] = $this->runJob(['count' => fn () => $this->withdraw($how)]);

        $this->assertSame(['count'], $claude->calls, 'files are neither measured nor sent');
        $this->assertSame([ReplyLog::STATUS_SKIPPED, 0], [$row->status, $posted]);
        $this->assertStringContainsString('#2', $row->error);
    }

    #[DataProvider('ways')]
    public function test_a_post_withdrawn_while_files_are_measured_stops_the_billed_request(string $how): void
    {
        [$row, $claude, $posted] = $this->runJob(['fit' => fn () => $this->withdraw($how)]);

        $this->assertSame(['count', 'fit'], $claude->calls);
        $this->assertSame([ReplyLog::STATUS_SKIPPED, 0], [$row->status, $posted]);
    }

    #[DataProvider('ways')]
    public function test_a_post_withdrawn_while_claude_writes_is_not_answered_in_public(string $how): void
    {
        [$row, , $posted] = $this->runJob(['reply' => fn () => $this->withdraw($how)]);

        $this->assertSame([ReplyLog::STATUS_FAILED, 0], [$row->status, $posted]);
        $this->assertStringStartsWith('not published: a post Claude was shown', $row->error);
        $this->assertSame(10, (int) $row->input_tokens, 'it was billed, so the ledger says so');
    }

    public function test_an_edited_post_does_not_cost_the_member_their_answer(): void
    {
        [$row, , $posted] = $this->runJob(['reply' => fn () => $this->database()->table('posts')
            ->where('id', self::SOURCE)->update(['content' => '<t><p>Post two</p></t>', 'edited_at' => '2026-01-02 10:00:00'])]);

        $this->assertSame([ReplyLog::STATUS_POSTED, 1], [$row->status, $posted]);
    }
}
