<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Ekumanov\ClaudeReply\Anthropic\ClaudeClient;
use Ekumanov\ClaudeReply\Context\Attachment;
use Ekumanov\ClaudeReply\Context\Attachments;
use Ekumanov\ClaudeReply\Reply\GeneratedFiles;
use RuntimeException;

/**
 * The queue kills the job at its timeout with nothing posted, so once a
 * deadline has passed nothing may start another request. No network here:
 * each of these must stop before making one.
 */
class DeadlineTest extends ClaudeReplyTestCase
{
    public function test_no_token_count_starts_after_the_deadline(): void
    {
        $claude = $this->app()->getContainer()->make(ClaudeClient::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no time left');
        $claude->countTokens('Forum', 'claude_user', 'text', deadline: microtime(true) - 1);
    }

    public function test_no_file_is_measured_after_the_job_deadline(): void
    {
        $claude = $this->app()->getContainer()->make(ClaudeClient::class);
        $files = new Attachments([new Attachment(1, 'member', 'a.txt', Attachment::TEXT, 'x')]);

        $result = $claude->fitAttachments($files, 'Forum', 'claude_user', 'text', 1, 1000, microtime(true) - 1);

        $this->assertSame([], $result->files);
        $this->assertStringContainsString('not measured in time', $result->skipped[0]);
    }

    public function test_a_measurement_cut_off_by_the_deadline_is_not_called_damaged(): void
    {
        $files = new Attachments([new Attachment(1, 'member', 'a.txt', Attachment::TEXT, 'x'), new Attachment(1, 'member', 'b.txt', Attachment::TEXT, 'x')]);
        $asked = 0;

        $result = $files->withinBudget(function () use (&$asked) {
            $asked++;
            usleep(60_000);

            return null;
        }, 1000, microtime(true) + 0.05);

        $this->assertSame(1, $asked);
        $this->assertCount(2, $result->skipped);
        $this->assertStringNotContainsString('damaged', implode("\n", $result->skipped));
    }

    public function test_no_generated_file_is_fetched_after_the_deadline(): void
    {
        $files = $this->app()->getContainer()->make(GeneratedFiles::class);

        $this->assertSame([], $files->publish(['file_1'], 1, microtime(true) - 1));
    }
}
