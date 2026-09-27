<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

interface ObjectStorage
{
    public function putPrivate(string $path, string $contents, string $contentType): void;

    public function get(string $path): string;

    public function delete(string $path): void;
}
