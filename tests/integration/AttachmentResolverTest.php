<?php

namespace Ekumanov\ClaudeReply\Tests\integration;

use Ekumanov\ClaudeReply\Context\Attachment;
use Ekumanov\ClaudeReply\Context\AttachmentResolver;
use Ekumanov\ClaudeReply\Context\Attachments;
use Ekumanov\ClaudeReply\Context\ContextPost;
use Ekumanov\ClaudeReply\Context\DiscussionContext;
use Ekumanov\ClaudeReply\Context\ImageNormalizer;
use Ekumanov\ClaudeReply\Context\SafeImageFetcher;
use Flarum\Foundation\Paths;
use Flarum\Post\CommentPost;
use Illuminate\Database\Schema\Blueprint;

/**
 * Files are read from every post the model is shown, not just the trigger and
 * what it quotes. Before 1.7.0 "@claude_user what do you make of this?" posted
 * under a photo, quoting nothing, got "I can't see images".
 */
class AttachmentResolverTest extends ClaudeReplyTestCase
{
    private const OTHER = 4;

    private function seed(): void
    {
        $db = $this->database();
        $schema = $db->getSchemaBuilder();

        if (! $schema->hasTable('fof_upload_files')) {
            $schema->create('fof_upload_files', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('actor_id')->nullable();
                $t->string('base_name');
                $t->string('path')->nullable();
                $t->string('url');
                $t->string('type');
                $t->unsignedInteger('size');
                $t->string('upload_method');
                $t->string('uuid')->nullable();
            });
        }
        $db->table('fof_upload_files')->delete();

        // On MySQL the CREATE TABLE above commits the test's transaction, so
        // the first test's rows outlive its rollback. Clear them, or every later
        // test collides with discussion 3 and its posts.
        $db->table('posts')->whereIn('id', [31, 32, 33, 34, 35])->delete();
        $db->table('discussion_tag')->where('discussion_id', 3)->delete();
        $db->table('discussions')->where('id', 3)->delete();

        $dir = $this->app()->getContainer()->make(Paths::class)->public.'/assets/files/t';
        @mkdir($dir, 0777, true);

        $big = imagecreatetruecolor(3000, 2000);
        ob_start();
        imagepng($big);
        file_put_contents("$dir/photo.png", ob_get_clean());

        $small = imagecreatetruecolor(40, 30);
        ob_start();
        imagepng($small);
        file_put_contents("$dir/other.png", ob_get_clean());

        file_put_contents("$dir/manual.pdf", "%PDF-1.4\n% test\n");
        file_put_contents("$dir/notes.txt", "C4 pin 1 = 3.3V\nC4 pin 2 = ground\n");
        file_put_contents("$dir/song.mp3", "ID3\x03\x00binary");

        $row = fn (int $id, int $actor, string $name, string $type, string $method = 'local') => [
            'id' => $id, 'actor_id' => $actor, 'base_name' => $name, 'path' => "t/$name",
            'url' => "https://files.example.com/t/$name", 'type' => $type,
            'size' => filesize("$dir/$name"), 'upload_method' => $method, 'uuid' => "uuid-$id",
        ];

        $db->table('fof_upload_files')->insert([
            $row(1, self::MEMBER, 'photo.png', 'image/png'),
            $row(2, self::OTHER, 'other.png', 'image/png'),
            $row(3, self::MEMBER, 'manual.pdf', 'application/pdf'),
            $row(4, self::MEMBER, 'notes.txt', 'text/plain'),
            $row(5, self::MEMBER, 'song.mp3', 'audio/mpeg'),
        ]);

        $db->table('users')->insertOrIgnore(['id' => self::OTHER, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1, 'joined_at' => '2026-01-01 10:00:00']);
        $db->table('discussions')->insert(['id' => 3, 'title' => 'Pedals', 'user_id' => self::MEMBER, 'last_post_number' => 5, 'comment_count' => 5, 'created_at' => '2026-01-01 10:00:00', 'is_private' => 0]);
        $db->table('discussion_tag')->insert(['discussion_id' => 3, 'tag_id' => self::ALLOWED_TAG]);

        $post = fn (int $id, int $number, int $user, string $xml) => [
            'id' => $id, 'discussion_id' => 3, 'number' => $number, 'user_id' => $user, 'type' => 'comment',
            'content' => $xml, 'created_at' => '2026-01-01 10:0'.$number.':00', 'is_private' => 0,
        ];

        $db->table('posts')->insert([
            // An embedded picture on a private address, and an old PDF.
            $post(31, 1, self::MEMBER, '<r><p><IMG src="http://127.0.0.1/secret.png">x</IMG> <UPL-FILE uuid="uuid-3">manual.pdf</UPL-FILE></p></r>'),
            // Another member's upload linked by URL (not theirs to share), and their own.
            $post(32, 2, self::OTHER, '<r><p><IMG src="https://files.example.com/t/photo.png">x</IMG> <UPL-IMAGE-PREVIEW uuid="uuid-2">x</UPL-IMAGE-PREVIEW></p></r>'),
            // The photo the question is about.
            $post(33, 3, self::MEMBER, '<r><p>Which pins? <UPL-IMAGE-PREVIEW uuid="uuid-1">x</UPL-IMAGE-PREVIEW></p></r>'),
            // The bot's own earlier reply, whose files are not re-read.
            $post(34, 4, self::BOT, '<r><p>Earlier answer <UPL-FILE uuid="uuid-4">notes.txt</UPL-FILE></p></r>'),
            // The trigger: mentions the bot, quotes nothing, carries a text file and audio.
            $post(35, 5, self::MEMBER, '<r><p><USERMENTION displayname="claude_user" id="2">@claude_user</USERMENTION> see above <UPL-FILE uuid="uuid-4">notes.txt</UPL-FILE> <UPL-FILE uuid="uuid-5">song.mp3</UPL-FILE></p></r>'),
        ]);
        $db->table('discussions')->where('id', 3)->update(['first_post_id' => 31, 'last_post_id' => 35]);
    }

    /** @param array<string, mixed>|null $change made to post #3 after the context was built */
    private function resolve(?array $change = null): Attachments
    {
        $this->app();
        $this->seed();

        if ($change !== null) {
            $this->database()->table('posts')->where('id', 33)->update($change);
        }

        $posts = [];
        foreach ([[31, 1, self::MEMBER], [32, 2, self::OTHER], [33, 3, self::MEMBER], [34, 4, self::BOT], [35, 5, self::MEMBER]] as [$id, $n, $u]) {
            $posts[] = new ContextPost($id, $n, "user$u", $u, "user$u", '2026-01-01', 'text', $n === 1, $n === 5);
        }

        $context = new DiscussionContext('Pedals', [], $posts, 0, 5, [1, 2, 3, 4, 5]);

        return $this->app()->getContainer()->make(AttachmentResolver::class)->resolve(CommentPost::find(35), $context);
    }

    public function test_files_in_posts_the_trigger_does_not_quote_are_read(): void
    {
        $result = $this->resolve();

        $this->assertSame(
            ['notes.txt', 'photo.png', 'other.png', 'manual.pdf'],
            array_map(fn (Attachment $a) => $a->name, $result->files),
            'trigger first, then pictures newest first, then documents'
        );
        $this->assertSame([5, 3, 2, 1], array_map(fn (Attachment $a) => $a->postNumber, $result->files));
        $this->assertSame(Attachment::TEXT, $result->files[0]->mediaType);
        $this->assertSame(Attachment::PDF, $result->files[3]->mediaType);
    }

    public function test_files_in_a_post_withdrawn_since_the_context_was_built_are_not_read(): void
    {
        foreach ([['hidden_at' => '2026-01-02 10:00:00'], ['is_private' => 1], ['discussion_id' => 2, 'number' => 9]] as $change) {
            $names = array_map(fn (Attachment $a) => $a->name, $this->resolve($change)->files);

            $this->assertSame(['notes.txt', 'other.png', 'manual.pdf'], $names, json_encode($change));
        }
    }

    public function test_another_members_upload_linked_by_url_is_not_read_or_fetched(): void
    {
        $result = $this->resolve();

        // photo.png is read once, in its uploader's post #3, never as #2's.
        $photos = array_filter($result->files, fn (Attachment $a) => $a->name === 'photo.png');
        $this->assertCount(1, $photos);
        $this->assertSame(3, array_values($photos)[0]->postNumber);
        $this->assertStringNotContainsString('photo.png', implode("\n", $result->skipped));
    }

    public function test_an_embedded_picture_on_a_private_address_is_refused(): void
    {
        $skipped = implode("\n", $this->resolve()->skipped);

        $this->assertStringContainsString('secret.png from 127.0.0.1', $skipped);
        $this->assertStringContainsString('could not be fetched', $skipped);
    }

    public function test_unreadable_types_are_reported_only_for_the_trigger(): void
    {
        $skipped = implode("\n", $this->resolve()->skipped);

        $this->assertStringContainsString('"song.mp3" (post #5', $skipped);
        $this->assertStringContainsString('only PDFs, images and text files', $skipped);
    }

    public function test_a_large_photo_is_scaled_to_the_api_edge(): void
    {
        $photo = array_values(array_filter($this->resolve()->files, fn (Attachment $a) => $a->name === 'photo.png'))[0];
        [$w, $h] = getimagesizefromstring($photo->bytes);

        $this->assertSame([ImageNormalizer::EDGE, 1045], [$w, $h]);
    }

    public function test_the_file_limit_names_the_posts_it_left_out(): void
    {
        $this->setting('ekumanov-claude-reply.max_attachments', '2');
        $result = $this->resolve();

        $this->assertSame(['notes.txt', 'photo.png'], array_map(fn (Attachment $a) => $a->name, $result->files));
        $this->assertStringContainsString('Files in posts #1, #2: over the limit of 2', implode("\n", $result->skipped));
    }

    public function test_a_post_others_quote_outranks_newer_pictures(): void
    {
        $this->setting('ekumanov-claude-reply.max_attachments', '2');
        $this->app();
        $this->seed();
        // The bot's own #4 quotes #2: #2's picture now beats the newer #3.
        $this->database()->table('posts')->where('id', 34)->update(['content' => '<r><p><POSTMENTION discussionid="3" displayname="other" id="32" number="2">@"other"#p32</POSTMENTION> nice</p></r>']);

        $posts = [];
        foreach ([[31, 1, self::MEMBER], [32, 2, self::OTHER], [33, 3, self::MEMBER], [34, 4, self::BOT], [35, 5, self::MEMBER]] as [$id, $n, $u]) {
            $posts[] = new ContextPost($id, $n, "user$u", $u, "user$u", '2026-01-01', 'text', $n === 1, $n === 5);
        }
        $result = $this->app()->getContainer()->make(AttachmentResolver::class)
            ->resolve(CommentPost::find(35), new DiscussionContext('Pedals', [], $posts, 0, 5, [1, 2, 3, 4, 5]));

        $this->assertSame(['notes.txt', 'other.png'], array_map(fn (Attachment $a) => $a->name, $result->files));
    }

    public function test_private_and_internal_addresses_are_never_fetched(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '192.168.0.1', '::1', '::ffff:127.0.0.1', 'fd00::1', '100.64.0.1'] as $ip) {
            $this->assertTrue(SafeImageFetcher::isPrivate($ip), $ip);
        }
        $this->assertFalse(SafeImageFetcher::isPrivate('1.1.1.1'));

        foreach (['http://localhost/a.png', 'http://127.0.0.1/a.png', 'https://example.com:8443/a.png', 'ftp://example.com/a.png', 'http://user:pw@example.com/a.png', 'http://[::1]/a.png'] as $url) {
            $this->assertNull(SafeImageFetcher::check($url), $url);
        }
    }
}
