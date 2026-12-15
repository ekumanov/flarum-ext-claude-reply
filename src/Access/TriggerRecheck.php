<?php

namespace Ekumanov\ClaudeReply\Access;

use Ekumanov\ClaudeReply\ReplyLog;
use Flarum\Post\CommentPost;
use Flarum\User\User;

/**
 * Is a queued trigger still one the bot may answer, where it was asked?
 *
 * The listener decided at post time; the worker runs seconds or minutes later.
 * In between a moderator may move the post into another discussion (fof/move-
 * posts, ekumanov/side-threads), retag the discussion out of the allowed tags,
 * make it private, or hide the post. The reply is published into the
 * discussion recorded at post time, while the context is read from the post's
 * CURRENT discussion: without this check a moved post had its new discussion's
 * posts sent to the API and the answer posted where readers of that discussion
 * might not be allowed to see them.
 *
 * Run at pickup (before anything is billed) and again just before publishing.
 */
final class TriggerRecheck
{
    public function __construct(private readonly TriggerGate $gate) {}

    /**
     * @return string|null why the bot must not answer, or null if it still may
     */
    public function reason(ReplyLog $row, ?CommentPost $trigger): ?string
    {
        if ($trigger === null || $trigger->hidden_at !== null) {
            return 'trigger post gone';
        }

        if ((bool) $trigger->is_private) {
            // Held for approval (flarum/approval marks those private).
            return 'trigger post not public';
        }

        if ((int) $trigger->discussion_id !== (int) $row->discussion_id) {
            return 'trigger post moved to another discussion';
        }

        $discussion = $trigger->discussion;

        if ($discussion === null || $discussion->hidden_at !== null) {
            return 'discussion gone';
        }

        if ((bool) $discussion->is_private) {
            return 'discussion is private';
        }

        $actor = User::query()->find($row->trigger_user_id);

        if ($actor === null) {
            return 'trigger author gone';
        }

        // The same gates the listener applied at post time: an admin who
        // removes a member from the allow-list right after a mention expects
        // that mention not to be answered.
        if (! $this->gate->user($actor)->allowed) {
            return 'trigger author no longer allowed';
        }

        if (! $this->gate->discussion($discussion, $actor)->allowed) {
            return 'discussion no longer in a tag the bot answers in';
        }

        return null;
    }
}
