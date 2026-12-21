<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Ekumanov\ClaudeReply\PostPublisher;
use Flarum\Post\CommentPost;
use Flarum\Post\PostSource;
use Flarum\User\User;

/**
 * A reply Claude publishes records how it was made, so Flarum 2.1 shows
 * "via Claude" next to it and post search can find or leave out its posts.
 */
class PostPublisherTest extends ClaudeReplyTestCase
{
    private function publish(string $content = 'A Bösendorfer, by the sound of it.'): CommentPost
    {
        $this->app();

        $post = $this->app()->getContainer()->make(PostPublisher::class)
            ->publish(1, User::findOrFail(self::BOT), $content);

        return CommentPost::findOrFail($post->id);
    }

    public function test_a_published_reply_is_marked_as_made_by_claude(): void
    {
        if (! class_exists(PostSource::class)) {
            $this->markTestSkipped('Post sources arrived in Flarum 2.1.');
        }

        $post = $this->publish();

        $this->assertSame('claude', $post->created_via);
        $this->assertSame('Claude', $post->created_via_name);
        // Still an ordinary post by the bot, not attributed to any address.
        $this->assertSame(self::BOT, $post->user_id);
        $this->assertSame(2, $post->number);
        $this->assertNull($post->ip_address);
    }

    /** @return array<string, mixed> The post's attributes as a member reads them. */
    private function readAsMember(int $id): array
    {
        $response = $this->send($this->request('GET', "/api/posts/$id", ['authenticatedAs' => self::MEMBER]));
        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    public function test_the_source_shows_where_the_forum_shows_sources(): void
    {
        if (! class_exists(PostSource::class)) {
            $this->markTestSkipped('Post sources arrived in Flarum 2.1.');
        }

        $this->setting('show_post_source', '1');

        $attributes = $this->readAsMember($this->publish()->id);

        $this->assertSame('claude', $attributes['source']);
        $this->assertSame('Claude', $attributes['sourceName']);
    }

    public function test_the_source_stays_hidden_where_the_forum_hides_sources(): void
    {
        if (! class_exists(PostSource::class)) {
            $this->markTestSkipped('Post sources arrived in Flarum 2.1.');
        }

        $attributes = $this->readAsMember($this->publish()->id);

        $this->assertArrayNotHasKey('source', $attributes);
        $this->assertArrayNotHasKey('sourceName', $attributes);
    }

    public function test_a_member_post_carries_no_source(): void
    {
        $this->app();

        $this->assertNull(CommentPost::findOrFail(1)->created_via ?? null);
    }
}
