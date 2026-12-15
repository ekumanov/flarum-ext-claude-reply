<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Ekumanov\ClaudeReply\Access\TriggerRecheck;
use Flarum\Post\CommentPost;

/**
 * A queued trigger is re-checked at pickup and before publishing: the reply
 * goes to the discussion recorded at post time, the context is read from the
 * post's current one, so a moved post must stop the job (Codex review C1).
 */
class TriggerRecheckTest extends ClaudeReplyTestCase
{
    private function reason(int $postId = 1): ?string
    {
        $this->app();

        $recheck = $this->app()->getContainer()->make(TriggerRecheck::class);

        return $recheck->reason($this->pendingRow($postId), CommentPost::find($postId));
    }

    public function test_an_unchanged_trigger_may_be_answered(): void
    {
        $this->assertNull($this->reason());
    }

    public function test_a_trigger_moved_to_another_discussion_is_refused(): void
    {
        $this->app();
        $row = $this->pendingRow();
        // A moderator moves the post (fof/move-posts, side-threads) before pickup.
        $this->database()->table('posts')->where('id', 1)->update(['discussion_id' => 2, 'number' => 2]);

        $recheck = $this->app()->getContainer()->make(TriggerRecheck::class);
        $this->assertSame('trigger post moved to another discussion', $recheck->reason($row, CommentPost::find(1)));
    }

    public function test_a_discussion_retagged_to_a_tag_the_bot_does_not_answer_in_is_refused(): void
    {
        $this->app();
        $this->database()->table('discussion_tag')->where('discussion_id', 1)->update(['tag_id' => self::DENIED_TAG]);

        $this->assertSame('discussion no longer in a tag the bot answers in', $this->reason());
    }

    public function test_a_discussion_made_private_is_refused(): void
    {
        $this->app();
        $this->database()->table('discussions')->where('id', 1)->update(['is_private' => 1]);

        $this->assertSame('discussion is private', $this->reason());
    }

    public function test_a_hidden_or_held_trigger_is_refused(): void
    {
        $this->app();
        $this->database()->table('posts')->where('id', 1)->update(['hidden_at' => '2026-01-02 10:00:00']);
        $this->assertSame('trigger post gone', $this->reason());

        $this->database()->table('posts')->where('id', 1)->update(['hidden_at' => null, 'is_private' => 1]);
        $this->assertSame('trigger post not public', $this->reason());
    }

    public function test_a_hidden_discussion_is_refused(): void
    {
        $this->app();
        $this->database()->table('discussions')->where('id', 1)->update(['hidden_at' => '2026-01-02 10:00:00']);

        $this->assertSame('discussion gone', $this->reason());
    }

    public function test_a_member_moved_to_the_deny_list_is_refused(): void
    {
        // Settings are read when the app boots, so set them before it does.
        $this->setting('ekumanov-claude-reply.allowed_user_ids', '');
        $this->setting('ekumanov-claude-reply.denied_user_ids', (string) self::MEMBER);
        $this->assertSame('trigger author no longer allowed', $this->reason());
    }

    public function test_a_deleted_trigger_author_is_refused(): void
    {
        $this->app();
        $row = $this->pendingRow();
        $this->database()->table('users')->where('id', self::MEMBER)->delete();

        $recheck = $this->app()->getContainer()->make(TriggerRecheck::class);
        $this->assertSame('trigger author gone', $recheck->reason($row, CommentPost::find(1)));
    }
}
