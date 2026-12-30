<?php

declare(strict_types=1);

namespace App\Media\Application;

use GdImage;
use RuntimeException;

/** Preserve the visual orientation of JPEG camera images when removing EXIF metadata from variants. */
final class ImageOrientation
{
    public static function normalize(GdImage $source, string $contents, string $mimeType): GdImage
    {
        if ('image/jpeg' !== $mimeType) {
            return $source;
        }
        $orientation = self::read($contents);
        $flip = match ($orientation) {
            2, 5, 7 => IMG_FLIP_HORIZONTAL,
            4 => IMG_FLIP_VERTICAL,
            default => null,
        };
        if (null !== $flip) {
            imageflip($source, $flip);
        }
        $degrees = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if (0 === $degrees) {
            return $source;
        }
        $rotated = imagerotate($source, $degrees, 0);
        if (false === $rotated) {
            throw new RuntimeException('Unable to rotate source image.');
        }

        return $rotated;
    }

    private static function read(string $contents): int
    {
        // A seekable temporary stream is sufficient for EXIF. Do not retain metadata or log it.
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if (false === $stream) {
            throw new RuntimeException('Unable to inspect image orientation.');
        }
        try {
            if (strlen($contents) !== fwrite($stream, $contents) || !rewind($stream)) {
                throw new RuntimeException('Unable to inspect image orientation.');
            }
            $metadata = @exif_read_data($stream, 'IFD0', true);
            $ifd = is_array($metadata) ? ($metadata['IFD0'] ?? null) : null;
            $value = is_array($ifd) ? ($ifd['Orientation'] ?? null) : null;

            return is_int($value) && $value >= 1 && $value <= 8 ? $value : 1;
        } finally {
            fclose($stream);
        }
    }

    private function __construct() {}
}
