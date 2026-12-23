<?php

namespace Ekumanov\ClaudeReply\Access;

use Ekumanov\ClaudeReply\Context\DiscussionContext;
use Flarum\Discussion\Discussion;

/**
 * Are the posts the model is shown still where, and as public as, they were?
 *
 * {@see TriggerRecheck} covers the post that mentioned the bot. Every other
 * post in the context can be withdrawn too while the job runs: hidden, deleted,
 * held as private, or moved to another discussion. Its files must then not be
 * sent, and an answer that may quote it must not be published.
 *
 * Uses the same `comments()` rule the context was built with. An edit is not a
 * withdrawal: fixing a typo must not cost a member their answer.
 */
final class SourceRecheck
{
    /**
     * @return string|null why the context may no longer be used, or null if it may
     */
    public function reason(int $discussionId, DiscussionContext $context): ?string
    {
        $ids = $context->postIds();

        if ($ids === []) {
            return null;
        }

        $still = Discussion::query()->find($discussionId)
            ?->comments()->whereIn('id', $ids)->pluck('id')->map('intval')->all() ?? [];

        $gone = array_values(array_filter($context->posts, fn ($post) => ! in_array($post->id, $still, true)));

        if ($gone === []) {
            return null;
        }

        return 'a post Claude was shown was hidden, moved or deleted (#'
            .implode(', #', array_slice(array_map(fn ($post) => $post->number, $gone), 0, 5))
            .(count($gone) > 5 ? ', …' : '').')';
    }
}
