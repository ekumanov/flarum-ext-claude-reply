<?php

namespace Ekumanov\ClaudeReply\Context;

use Ekumanov\ClaudeReply\BotAccount;
use Ekumanov\ClaudeReply\Settings\SettingsRepository;
use Flarum\Foundation\Paths;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;
use s9e\TextFormatter\Utils;
use Throwable;

/**
 * Finds the files and pictures in the posts a reply is shown, and loads their
 * bytes: fof/upload PDFs, images and text files, plus pictures members embed
 * from elsewhere (`![](https://…)`, `[img]`).
 *
 * Which posts: every post in the context, in an order that spends the file
 * limit and the token budget where they matter most —
 *   1. the post that mentioned the bot, and the posts it quotes or replies to;
 *   2. pictures in the other posts, newest first;
 *   3. PDFs and text files in the other posts, newest first.
 * Within 2 and 3, posts that other shown posts quote or reply to go first.
 * Before 1.7.0 only tier 1 was read, so "@claude what do you make of the photo
 * above?" got "I can't see images" — the commonest way to ask is to mention it
 * in a fresh post that quotes nothing. Pictures come before documents in tier
 * 2 because they are cheap (~1.5k tokens) and usually what a thread is
 * discussing; a PDF from far up the thread can cost 45k.
 *
 * Whose files: an upload is read only in a post by the member who uploaded it.
 * fof/upload BBCode is plain text, so anyone can type `[upl-file uuid=…]` with
 * somebody else's uuid; the forum renders nothing useful for it, but this
 * resolver would otherwise read the file and repeat its contents in public.
 * Private-shared files are never read for the same reason. (A quoted upload
 * is still read — in the quoted post, by its own author.) Embedded pictures
 * from other hosts have no owner to check; they are on display to every reader
 * of the post anyway.
 *
 * Bytes are read the way fof/upload's own downloader reads them: from disk for
 * local uploads, over HTTP from the stored URL for everything else. Other
 * hosts are fetched through {@see SafeImageFetcher}, since the URL is chosen by
 * whoever wrote the post. Everything is sent to the API inline (base64) rather
 * than as a URL, because the file host may sit behind bot protection that
 * Anthropic's fetcher would not get through.
 */
final class AttachmentResolver
{
    /** fof/upload's templates that carry a file uuid: file, image, image-preview. */
    private const UUID_PATTERN = '/<UPL-(?:FILE|IMAGE|IMAGE-PREVIEW)\b[^>]*\buuid="([^"]+)"/i';

    /** Read before scaling down; a phone photo is 3–8 MB. */
    public const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    /** Well under the API's 32 MB request limit once base64 adds a third. */
    public const MAX_PDF_BYTES = 10 * 1024 * 1024;

    /** About 130k tokens of text; the budget decides how much of that fits. */
    public const MAX_TEXT_BYTES = 512 * 1024;

    /**
     * Every file read for one reply, uploads and other hosts alike, shares this
     * many seconds. It runs before the API turn's own budget starts, so it has
     * to stay small for both to fit inside GenerateReplyJob's timeout.
     */
    public const LOAD_SECONDS = 30.0;

    private const TIER_POINTED = 0;
    private const TIER_PICTURE = 1;
    private const TIER_DOCUMENT = 2;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly ConnectionInterface $db,
        private readonly Paths $paths,
        private readonly LoggerInterface $log,
        private readonly BotAccount $bot,
        private readonly SafeImageFetcher $fetcher,
    ) {}

    public function resolve(CommentPost $trigger, DiscussionContext $context): Attachments
    {
        $max = $this->settings->maxAttachments();

        if ($max === 0) {
            return new Attachments();
        }

        $pointed = $this->pointedPostIds($trigger, $context);
        $ids = array_values(array_unique([...$pointed, ...$this->newestFirst($context)]));
        $botId = $this->bot->id();

        // Through the discussion's own comments(), not by id alone: a post hidden,
        // made private or moved away since the context was built must not have
        // its files read. See SourceRecheck for the rest of the job.
        $posts = $trigger->discussion?->comments()->whereIn('id', $ids)->with('user')->get()->keyBy('id') ?? new Collection();
        $refs = self::referenceCounts($posts->all());
        $uploads = $this->hasUploads();

        // Gather every candidate first, so the tiers can be ordered across posts
        // before a single byte is downloaded.
        $candidates = [];
        $skipped = [];
        $seen = [];

        foreach ($ids as $id) {
            $post = $posts->get($id);

            if ($post === null || $post->user_id === null || ($botId !== null && (int) $post->user_id === $botId)) {
                continue;
            }

            $isPointed = in_array($id, $pointed, true);
            $author = (string) ($post->user?->display_name ?? '[deleted user]');

            foreach ($this->filesIn($post, $uploads) as $file) {
                if (isset($seen[$file['key']])) {
                    continue;
                }
                $seen[$file['key']] = true;

                $file['post'] = $post;
                $file['author'] = $author;
                $file['label'] = sprintf('"%s" (post #%d by %s)', $file['name'], $post->number, $author);

                if ($file['kind'] === null) {
                    // Audio, archives, MIDI: say so only where someone pointed at
                    // the post, or a busy music thread fills the note with noise.
                    if ($isPointed) {
                        $skipped[] = "{$file['label']}: only PDFs, images and text files can be read";
                    }
                    continue;
                }

                $file['tier'] = $isPointed ? self::TIER_POINTED : ($file['kind'] === 'image' ? self::TIER_PICTURE : self::TIER_DOCUMENT);
                $file['refs'] = $isPointed ? 0 : ($refs[(int) $id] ?? 0);
                $candidates[] = $file;
            }
        }

        // Stable: within a tier, posts keep the order above (pointed first,
        // then newest first), and a post's files keep theirs.
        // Within a tier, a post other posts quote or reply to comes first: on
        // d/613 the pinout diagram everyone kept quoting lost its slot to
        // newer, unreferenced photos.
        usort($candidates, fn (array $a, array $b) => [$a['tier'], $b['refs']] <=> [$b['tier'], $a['refs']]);

        $files = [];
        $overLimit = [];
        $deadline = microtime(true) + self::LOAD_SECONDS;

        foreach ($candidates as $c) {
            if (count($files) >= $max) {
                $overLimit[(int) $c['post']->number] = true;
                continue;
            }

            if ($deadline - microtime(true) < 1.0) {
                $skipped[] = "{$c['label']}: not loaded, the time for reading files ran out";
                continue;
            }

            $loaded = $this->load($c, $deadline, $reason);

            if ($loaded === null) {
                $skipped[] = "{$c['label']}: {$reason}";
                continue;
            }

            [$bytes, $type] = $loaded;
            $files[] = new Attachment((int) $c['post']->number, $c['author'], $c['name'], $type, $bytes);
        }

        if ($overLimit !== []) {
            $numbers = array_keys($overLimit);
            sort($numbers);
            $skipped[] = 'Files in post'.(count($numbers) > 1 ? 's' : '').' #'.implode(', #', $numbers)
                .": over the limit of {$max} files per reply (the post that mentioned you and what it quotes come first, then the newest posts)";
        }

        return new Attachments($files, $skipped);
    }

    /**
     * The trigger, then the shown posts it quotes or replies to.
     *
     * @return list<int>
     */
    private function pointedPostIds(CommentPost $trigger, DiscussionContext $context): array
    {
        $shown = $context->postIds();
        $ids = [(int) $trigger->id];

        foreach (ContextBuilder::quotedPostIds($trigger) as $id) {
            if (in_array($id, $shown, true) && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * How many other shown posts quote or reply to each post.
     *
     * @param list<Post> $posts
     * @return array<int, int> post id => count
     */
    private static function referenceCounts(array $posts): array
    {
        $counts = [];

        foreach ($posts as $post) {
            try {
                $ids = Utils::getAttributeValues((string) $post->parsed_content, 'POSTMENTION', 'id');
            } catch (Throwable) {
                continue;
            }

            foreach (array_unique(array_map('intval', $ids)) as $id) {
                if ($id !== (int) $post->id) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /** @return list<int> */
    private function newestFirst(DiscussionContext $context): array
    {
        $posts = $context->posts;
        usort($posts, fn (ContextPost $a, ContextPost $b) => $b->number <=> $a->number);

        return array_map(fn (ContextPost $p) => $p->id, $posts);
    }

    /**
     * The files one post's markup refers to: its author's own fof/upload files
     * (by uuid tag or by an image whose URL is the upload's), in upload order,
     * then pictures embedded from elsewhere, in the order they appear.
     *
     * `kind` is 'pdf', 'image', 'text', or null for a type that cannot be read.
     *
     * @return list<array{key: string, name: string, kind: ?string, row: ?object, url: ?string}>
     */
    private function filesIn(Post $post, bool $uploads): array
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

        $files = [];
        $uploadUrls = [];

        if ($uploads) {
            // Every row the markup names, whoever uploaded it: a URL that IS an
            // upload must never fall through to the external fetcher, which
            // would read another member's (or a private-shared) file by link.
            $rows = $this->db->table('fof_upload_files')
                ->where(function ($q) use ($uuids, $urls) {
                    $q->whereIn('uuid', $uuids ?: [''])->orWhereIn('url', $urls ?: ['']);
                })
                ->orderBy('id')
                ->get(['id', 'actor_id', 'base_name', 'path', 'url', 'type', 'size', 'upload_method']);

            foreach ($rows as $row) {
                $uploadUrls[(string) $row->url] = true;

                if ((int) $row->actor_id !== (int) $post->user_id || $row->upload_method === 'private-shared') {
                    continue;
                }

                $files[] = [
                    'key' => 'upload:'.$row->id,
                    'name' => (string) $row->base_name,
                    'kind' => self::kindOf(strtolower((string) $row->type)),
                    'row' => $row,
                    'url' => null,
                ];
            }
        }

        foreach ($urls as $url) {
            if (isset($uploadUrls[$url]) || ! preg_match('#^https?://#i', $url)) {
                continue;
            }

            $files[] = [
                'key' => 'url:'.$url,
                'name' => self::nameFromUrl($url),
                'kind' => 'image',
                'row' => null,
                'url' => $url,
            ];
        }

        return $files;
    }

    private static function kindOf(string $type): ?string
    {
        return match (true) {
            $type === Attachment::PDF => 'pdf',
            in_array($type, Attachment::IMAGE_TYPES, true) => 'image',
            in_array($type, Attachment::TEXT_TYPES, true) => 'text',
            default => null,
        };
    }

    private static function nameFromUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $base = rawurldecode(basename($path));
        $host = (string) parse_url($url, PHP_URL_HOST);

        return ($base !== '' && $base !== '/' ? mb_substr($base, 0, 80) : 'image').($host !== '' ? " from {$host}" : '');
    }

    /**
     * @param array<string, mixed> $c
     * @return array{0: string, 1: string}|null [bytes, media type]
     */
    private function load(array $c, float $deadline, ?string &$reason): ?array
    {
        $reason = 'could not be loaded';
        $limit = match ($c['kind']) {
            'pdf' => self::MAX_PDF_BYTES,
            'text' => self::MAX_TEXT_BYTES,
            default => self::MAX_IMAGE_BYTES,
        };

        if ($c['row'] !== null && (int) $c['row']->size > $limit) {
            $reason = 'larger than '.round($limit / 1048576, 1).' MB';

            return null;
        }

        $bytes = $c['row'] !== null
            ? $this->readUpload($c['row'], $limit, $deadline)
            : $this->fetcher->fetch((string) $c['url'], $limit, $deadline);

        if ($bytes === null) {
            if ($c['row'] === null) {
                $reason = 'the picture could not be fetched from its host';
            }

            return null;
        }

        if ($c['kind'] === 'text') {
            $text = Attachment::asText($bytes);

            return $text === null ? null : [$text, Attachment::TEXT];
        }

        $sniffed = Attachment::sniff($bytes);

        if ($sniffed === null || ($sniffed === Attachment::PDF) !== ($c['kind'] === 'pdf')) {
            return null;
        }

        if ($sniffed === Attachment::PDF) {
            return [$bytes, $sniffed];
        }

        $fitted = ImageNormalizer::fit($bytes, $sniffed);

        if ($fitted === null) {
            $reason = 'the picture is too large or damaged to send';
        }

        return $fitted;
    }

    private function readUpload(object $row, int $limit, float $deadline): ?string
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

                $left = max(1.0, min(20.0, $deadline - microtime(true)));
                $response = (new GuzzleClient(['timeout' => $left, 'connect_timeout' => min(5.0, $left)]))->get($url);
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
