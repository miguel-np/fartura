<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Application\Port\ObjectStorage;
use finfo;
use InvalidArgumentException;

final class ImageUploadService
{
    private const MAX_BYTES = 8388608;

    /** @var list<string> */
    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly ObjectStorage $storage,
    ) {}

    public function store(string $contents): string
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Image exceeds the 8 MiB limit.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($contents);
        if (!is_string($mime) || !in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported image type.');
        }

        $image = @getimagesizefromstring($contents);
        if (false === $image || $image[0] < 1 || $image[1] < 1 || $image[0] > 10000 || $image[1] > 10000) {
            throw new InvalidArgumentException('Invalid image dimensions.');
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        };
        $path = 'recipes/' . bin2hex(random_bytes(16)) . '.' . $extension;

        $this->storage->putPrivate($path, $contents, $mime);

        return $path;
    }
}
