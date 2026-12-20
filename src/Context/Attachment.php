<?php

namespace Ekumanov\ClaudeReply\Context;

/**
 * One uploaded file the model is handed alongside the discussion text: a PDF
 * as a `document` block, a picture as an `image` block.
 *
 * In the post text an upload is only a BBCode placeholder —
 * `[upl-file uuid=… size=…]name.pdf[/upl-file]` — which tells the model a file
 * exists and nothing about what is in it. This carries the bytes.
 */
final readonly class Attachment
{
    public const PDF = 'application/pdf';

    /** A plain-text upload (notes, CSV, JSON, a log), sent as a text document. */
    public const TEXT = 'text/plain';

    /** Stored upload types read as text, once the bytes prove to be UTF-8 text. */
    public const TEXT_TYPES = ['text/plain', 'text/csv', 'text/markdown', 'text/x-markdown', 'text/tab-separated-values', 'application/json', 'text/xml', 'application/xml'];

    /** The image types the Messages API accepts. */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(
        public int $postNumber,
        public string $author,
        public string $name,
        public string $mediaType,
        public string $bytes,
    ) {}

    public function isPdf(): bool
    {
        return $this->mediaType === self::PDF;
    }

    public function isText(): bool
    {
        return $this->mediaType === self::TEXT;
    }

    public function isImage(): bool
    {
        return in_array($this->mediaType, self::IMAGE_TYPES, true);
    }

    /** How the file is introduced to the model, and named in the job log. */
    public function label(): string
    {
        return sprintf('"%s" (%s, attached to post #%d by %s)', $this->name, $this->isPdf() ? 'PDF' : ($this->isText() ? 'text file' : 'image'), $this->postNumber, $this->author);
    }

    /**
     * The content blocks for this file: a one-line caption, then the file.
     *
     * The caption is what ties the file back to the placeholder in the post —
     * an image block carries no name of its own.
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(int $index): array
    {
        $caption = ['type' => 'text', 'text' => "Attachment {$index}: ".$this->label()];

        if ($this->isText()) {
            return [$caption, ['type' => 'document', 'source' => ['type' => 'text', 'mediaType' => self::TEXT, 'data' => $this->bytes], 'title' => $this->name]];
        }
        $source  = ['type' => 'base64', 'mediaType' => $this->mediaType, 'data' => base64_encode($this->bytes)];

        if ($this->isPdf()) {
            return [$caption, ['type' => 'document', 'source' => $source, 'title' => $this->name]];
        }

        return [$caption, ['type' => 'image', 'source' => $source]];
    }

    /**
     * Sniff the type from the bytes rather than trusting the stored MIME type
     * or the extension: both come from the uploader.
     */
    public static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, '%PDF-') => self::PDF,
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'image/gif',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    /**
     * Whether bytes are readable text: valid UTF-8 (a BOM is dropped) with no
     * NUL bytes. Returns the text, or null for anything binary.
     */
    public static function asText(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }

        if (trim($bytes) === '' || str_contains($bytes, "\0") || ! mb_check_encoding($bytes, 'UTF-8')) {
            return null;
        }

        return $bytes;
    }
}
