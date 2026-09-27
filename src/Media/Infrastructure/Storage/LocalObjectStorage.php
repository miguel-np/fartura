<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Storage;

use App\Media\Application\Port\ObjectStorage;
use RuntimeException;

final class LocalObjectStorage implements ObjectStorage
{
    public function __construct(
        private readonly string $directory,
    ) {}

    public function putPrivate(string $path, string $contents, string $contentType): void
    {
        unset($contentType);
        $target = $this->directory . '/' . ltrim($path, '/');
        $directory = dirname($target);

        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create media directory.');
        }

        if (false === file_put_contents($target, $contents, LOCK_EX)) {
            throw new RuntimeException('Unable to persist media object.');
        }
    }

    public function get(string $path): string
    {
        $target = $this->directory . '/' . ltrim($path, '/');
        $contents = @file_get_contents($target);
        if (false === $contents) {
            throw new RuntimeException('Unable to read media object.');
        }

        return $contents;
    }

    public function delete(string $path): void
    {
        $target = $this->directory . '/' . ltrim($path, '/');
        if (is_file($target) && !unlink($target)) {
            throw new RuntimeException('Unable to delete media object.');
        }
    }
}
