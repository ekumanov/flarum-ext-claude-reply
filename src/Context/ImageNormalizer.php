<?php

namespace Ekumanov\ClaudeReply\Context;

use Throwable;

/**
 * Makes a picture fit what the Messages API takes: at most 5 MB, at most
 * 8000 px a side, and upright.
 *
 * A phone photo is routinely 4000 px and 3–8 MB, and stores its rotation in
 * EXIF rather than in the pixels, so sent as-is it is either refused for size
 * or read sideways. The API scales anything past 1568 px down before the model
 * sees it, so shrinking to that edge here costs nothing in what the model can
 * make out (or in tokens) and keeps the request small.
 *
 * Needs GD to re-encode. Without it a picture that already fits is passed
 * through untouched and one that does not is refused.
 */
final class ImageNormalizer
{
    /** The edge the API scales to anyway. */
    public const EDGE = 1568;

    /**
     * The API's limit is 5 MB for one image, measured on the base64 payload,
     * which is a third larger than the bytes.
     */
    public const MAX_BYTES = 3_750_000;

    /** Past this a decode would need gigabytes; such a file is not a photo. */
    private const MAX_PIXELS = 60_000_000;

    /**
     * @return array{0: string, 1: string}|null [bytes, media type], or null if
     *                                          it cannot be made to fit
     */
    public static function fit(string $bytes, string $type): ?array
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        [$w, $h] = $info;
        $orientation = $type === 'image/jpeg' ? self::orientation($bytes) : 1;
        $fits = strlen($bytes) <= self::MAX_BYTES && max($w, $h) <= self::EDGE;

        if ($fits && $orientation === 1) {
            return [$bytes, $type];
        }

        $canDecode = function_exists('imagecreatefromstring') && $w * $h <= self::MAX_PIXELS
            && ($type !== 'image/webp' || function_exists('imagewebp'));

        if (! $canDecode) {
            return strlen($bytes) <= self::MAX_BYTES && max($w, $h) <= 8000 ? [$bytes, $type] : null;
        }

        try {
            $img = @imagecreatefromstring($bytes);

            if ($img === false) {
                return null;
            }

            $img = self::upright($img, $orientation);
            $w = imagesx($img);
            $h = imagesy($img);

            if (max($w, $h) > self::EDGE) {
                $scale = self::EDGE / max($w, $h);
                $nw = max(1, (int) round($w * $scale));
                $nh = max(1, (int) round($h * $scale));
                // imagecopyresampled, not imagescale: imagescale's bicubic mode
                // returns false on some GD builds, which left photos full size.
                $scaled = imagecreatetruecolor($nw, $nh);
                imagealphablending($scaled, false);
                imagesavealpha($scaled, true);

                if (! imagecopyresampled($scaled, $img, 0, 0, 0, 0, $nw, $nh, $w, $h)) {
                    return null;
                }
                $img = $scaled;
            }

            // PNG and GIF may carry transparency, which JPEG would turn black.
            $png = in_array($type, ['image/png', 'image/gif'], true);
            ob_start();

            if ($png) {
                imagesavealpha($img, true);
                imagepng($img, null, 6);
            } else {
                imagejpeg($img, null, 85);
            }

            $out = (string) ob_get_clean();

            // A photo saved as PNG can stay too big even at 1568 px: JPEG it.
            if ($png && strlen($out) > self::MAX_BYTES) {
                $png = false;
                ob_start();
                imagejpeg($img, null, 85);
                $out = (string) ob_get_clean();
            }
        } catch (Throwable) {
            return null;
        }

        if ($out === '' || strlen($out) > self::MAX_BYTES) {
            return null;
        }

        return [$out, $png ? 'image/png' : 'image/jpeg'];
    }

    private static function orientation(string $bytes): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        try {
            $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        } catch (Throwable) {
            return 1;
        }

        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    /** Apply an EXIF orientation to the pixels (imagerotate turns counter-clockwise). */
    private static function upright(\GdImage $img, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($img, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };

        if ($angle !== 0) {
            $rotated = imagerotate($img, $angle, 0);

            if ($rotated !== false) {
                return $rotated;
            }
        }

        return $img;
    }
}
