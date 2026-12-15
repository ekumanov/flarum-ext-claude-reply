<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Carbon\Carbon;
use Ekumanov\ClaudeReply\ReplyLog;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;

abstract class ClaudeReplyTestCase extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const BOT = 2;
    protected const MEMBER = 3;
    protected const ALLOWED_TAG = 1;
    protected const DENIED_TAG = 2;

    protected function setUp(): void
    {
        parent::setUp();

        putenv('ANTHROPIC_API_KEY=test-key');

        $this->extension('flarum-tags', 'flarum-mentions', 'ekumanov-claude-reply');

        $past = '2026-01-01 10:00:00';
        $mention = '<r><p><USERMENTION displayname="claude_user" id="2">@claude_user</USERMENTION> which piano?</p></r>';

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => self::BOT, 'username' => 'claude_user', 'email' => 'bot@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::MEMBER, 'username' => 'member', 'email' => 'member@machine.local', 'is_email_confirmed' => 1],
            ],
            'tags' => [
                ['id' => self::ALLOWED_TAG, 'name' => 'Pianos', 'slug' => 'pianos', 'position' => 0, 'is_hidden' => 0, 'is_restricted' => 0],
                ['id' => self::DENIED_TAG, 'name' => 'Private chat', 'slug' => 'private-chat', 'position' => 1, 'is_hidden' => 0, 'is_restricted' => 0],
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Pianos', 'user_id' => self::MEMBER, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $past, 'is_private' => 0],
                ['id' => 2, 'title' => 'Elsewhere', 'user_id' => self::MEMBER, 'first_post_id' => 2, 'last_post_id' => 2, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $past, 'is_private' => 0],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => self::ALLOWED_TAG],
                ['discussion_id' => 2, 'tag_id' => self::ALLOWED_TAG],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => self::MEMBER, 'type' => 'comment', 'content' => $mention, 'created_at' => $past, 'is_private' => 0],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => self::MEMBER, 'type' => 'comment', 'content' => '<t><p>Other</p></t>', 'created_at' => $past, 'is_private' => 0],
            ],
            'group_permission' => [
                ['permission' => 'discussion.reply', 'group_id' => 3],
            ],
        ]);

        $this->setting('ekumanov-claude-reply.enabled', '1');
        $this->setting('ekumanov-claude-reply.bot_user_id', (string) self::BOT);
        $this->setting('ekumanov-claude-reply.allowed_user_ids', (string) self::MEMBER);
        $this->setting('ekumanov-claude-reply.allowed_tag_ids', (string) self::ALLOWED_TAG);
    }

    protected function pendingRow(int $postId = 1, int $discussionId = 1): ReplyLog
    {
        $row = new ReplyLog();
        $row->discussion_id = $discussionId;
        $row->trigger_post_id = $postId;
        $row->trigger_user_id = self::MEMBER;
        $row->status = ReplyLog::STATUS_PENDING;
        $row->created_at = Carbon::now();
        $row->save();

        return $row;
    }
}
