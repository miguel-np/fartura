<?php

declare(strict_types=1);

namespace App\Media\Application;

use finfo;
use InvalidArgumentException;

/** Bounds encoded bytes and decoded dimensions, including when a worker reprocesses a stored original. */
final class ImageInputPolicy
{
    public const MAX_BYTES = 8388608;
    public const MAX_PIXELS = 16000000;
    private const MAX_SIDE = 10000;

    /** @return array{mimeType:string,width:int,height:int} */
    public static function inspect(string $contents): array
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Image exceeds the 8 MiB limit.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!is_string($mime) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new InvalidArgumentException('Unsupported image type.');
        }

        $image = @getimagesizefromstring($contents);
        if (false === $image || $image[0] < 1 || $image[1] < 1 || $image[0] > self::MAX_SIDE || $image[1] > self::MAX_SIDE) {
            throw new InvalidArgumentException('Invalid image dimensions.');
        }
        if ($image[0] * $image[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Image exceeds the 16 megapixel limit.');
        }

        return ['mimeType' => $mime, 'width' => $image[0], 'height' => $image[1]];
    }

    private function __construct() {}
}
