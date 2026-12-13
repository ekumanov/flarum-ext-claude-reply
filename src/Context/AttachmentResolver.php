<?php

namespace Ekumanov\ClaudeReply\Context;

use Ekumanov\ClaudeReply\Settings\SettingsRepository;
use Flarum\Foundation\Paths;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use s9e\TextFormatter\Utils;
use Throwable;

/**
 * Finds the PDFs and pictures uploaded (with fof/upload) to the posts a reply
 * is about, and loads their bytes.
 *
 * Which posts: the one that mentioned the bot, and the posts it quotes or
 * replies to. Not the whole thread. A PDF costs thousands of tokens a page, and
 * a file three screens up that nobody pointed at is not what was asked about.
 *
 * Whose files: only the post author's own uploads. fof/upload BBCode is plain
 * text, so anyone can type `[upl-file uuid=…]` with somebody else's uuid; the
 * forum would render nothing useful for it, but this resolver would otherwise
 * read the file and repeat its contents in public. Private-shared files are
 * never read for the same reason.
 *
 * Bytes are read the way fof/upload's own downloader reads them: from disk for
 * local uploads, over HTTP from the stored URL for everything else. They are
 * sent to the API inline (base64) rather than as a URL, because the file host
 * may sit behind bot protection that Anthropic's fetcher would not get through.
 *
 * Optional on fof/upload: without its table this returns nothing.
 */
final class AttachmentResolver
{
    /** fof/upload's templates that carry a file uuid: file, image, image-preview. */
    private const UUID_PATTERN = '/<UPL-(?:FILE|IMAGE|IMAGE-PREVIEW)\b[^>]*\buuid="([^"]+)"/i';

    /**
     * An upload in a post's unparsed text. The uuid is required: without it,
     * text that only talks about the tag matched too (the bot's own earlier
     * reply, explaining that it saw `[upl-file …]` placeholders).
     */
    private const BBCODE_PATTERN = '/\[upl-(?:file|image|image-preview)\b[^\]]*\buuid=/i';

    /** The API's limit for one image. */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** Well under the API's 32 MB request limit once base64 adds a third. */
    public const MAX_PDF_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly ConnectionInterface $db,
        private readonly Paths $paths,
        private readonly LoggerInterface $log,
    ) {}

    public function resolve(CommentPost $trigger, DiscussionContext $context): Attachments
    {
        $max = $this->settings->maxAttachments();

        if ($max === 0 || ! $this->hasUploads()) {
            return new Attachments();
        }

        // Trigger first, then what it points at — but only posts the model was
        // actually shown, so every file has a post to belong to.
        $shown = $context->postIds();
        $ids   = [(int) $trigger->id];

        foreach (ContextBuilder::quotedPostIds($trigger) as $id) {
            if (in_array($id, $shown, true) && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        $posts = Post::query()->whereIn('id', $ids)->with('user')->get()->keyBy('id');

        $files   = [];
        $skipped = [];
        $seen    = [];

        foreach ($ids as $id) {
            $post = $posts->get($id);

            if ($post === null || $post->user_id === null) {
                continue;
            }

            $author = (string) ($post->user?->display_name ?? '[deleted user]');

            foreach ($this->uploadsIn($post) as $row) {
                if (isset($seen[$row->id])) {
                    continue;
                }
                $seen[$row->id] = true;

                $name  = (string) $row->base_name;
                $label = sprintf('"%s" (post #%d by %s)', $name, $post->number, $author);
                $type  = strtolower((string) $row->type);
                $isPdf = $type === Attachment::PDF;

                if (! $isPdf && ! in_array($type, Attachment::IMAGE_TYPES, true)) {
                    $skipped[] = "{$label}: only PDFs and images can be read";
                    continue;
                }

                if (count($files) >= $max) {
                    $skipped[] = "{$label}: over the limit of {$max} files per reply";
                    continue;
                }

                $limit = $isPdf ? self::MAX_PDF_BYTES : self::MAX_IMAGE_BYTES;

                if ((int) $row->size > $limit) {
                    $skipped[] = "{$label}: larger than ".(int) ($limit / 1048576).' MB';
                    continue;
                }

                $bytes = $this->read($row, $limit);
                $sniffed = $bytes === null ? null : Attachment::sniff($bytes);

                if ($sniffed === null || ($sniffed === Attachment::PDF) !== $isPdf) {
                    $skipped[] = "{$label}: could not be loaded";
                    continue;
                }

                $files[] = new Attachment((int) $post->number, $author, $name, $sniffed, $bytes);
            }
        }

        $elsewhere = $this->uploadsElsewhere($context, $ids);

        if ($elsewhere !== []) {
            $skipped[] = 'Uploads in post'.(count($elsewhere) > 1 ? 's' : '').' #'.implode(', #', $elsewhere)
                .': files are read only from the post that mentioned you and the posts it replies to or quotes. '
                .'To have one read, a member mentions you in a reply to (or a quote of) the post it is attached to.';
        }

        return new Attachments($files, $skipped);
    }

    /**
     * Numbers of the posts shown to the model that carry uploads it was not
     * given because they are out of scope.
     *
     * Without this the model sees `[upl-file …]` placeholders, gets no files,
     * and guesses at a fault — on the forum this was built for it told a
     * member that the new feature "didn't take".
     *
     * @param list<int> $inScope post ids whose uploads were considered
     * @return list<int>
     */
    private function uploadsElsewhere(DiscussionContext $context, array $inScope): array
    {
        $numbers = [];

        foreach ($context->posts as $post) {
            if (! in_array($post->id, $inScope, true) && preg_match(self::BBCODE_PATTERN, $post->text)) {
                $numbers[] = $post->number;
            }
        }

        return $numbers;
    }

    /**
     * The post author's own uploads that this post's markup refers to, in the
     * order fof/upload stored them.
     *
     * Two ways a post points at an upload: a fof/upload tag carrying the uuid,
     * or a plain Markdown image whose URL is an upload's URL (fof/upload's
     * "markdown image" template inserts exactly that).
     *
     * @return list<object>
     */
    private function uploadsIn(Post $post): array
    {
        $xml = (string) $post->parsed_content;

        preg_match_all(self::UUID_PATTERN, $xml, $m);
        $uuids = array_values(array_unique($m[1]));

        try {
            $urls = array_values(array_unique(Utils::getAttributeValues($xml, 'IMG', 'src')));
        } catch (Throwable) {
            $urls = [];
        }

        if ($uuids === [] && $urls === []) {
            return [];
        }

        return $this->db->table('fof_upload_files')
            ->where('actor_id', $post->user_id)
            ->where('upload_method', '!=', 'private-shared')
            ->where(function ($q) use ($uuids, $urls) {
                $q->whereIn('uuid', $uuids ?: [''])->orWhereIn('url', $urls ?: ['']);
            })
            ->orderBy('id')
            ->get(['id', 'base_name', 'path', 'url', 'type', 'size', 'upload_method'])
            ->all();
    }

    private function read(object $row, int $limit): ?string
    {
        try {
            if ($row->upload_method === 'local') {
                $path = $this->paths->public.'/assets/files/'.$row->path;
                $bytes = is_file($path) ? file_get_contents($path, false, null, 0, $limit + 1) : false;
            } else {
                $url = (string) $row->url;

                if (! preg_match('#^https?://#i', $url)) {
                    return null;
                }

                $response = (new GuzzleClient(['timeout' => 20, 'connect_timeout' => 5]))->get($url);
                $bytes = (string) $response->getBody();
            }
        } catch (Throwable $e) {
            $this->log->warning('claude-reply: could not load an uploaded file', [
                'file_id' => $row->id,
                'err' => $e->getMessage(),
            ]);

            return null;
        }

        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > $limit) {
            return null;
        }

        return $bytes;
    }

    private function hasUploads(): bool
    {
        try {
            return $this->db->getSchemaBuilder()->hasTable('fof_upload_files');
        } catch (Throwable) {
            return false;
        }
    }
}
