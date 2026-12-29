<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

use InvalidArgumentException;

final readonly class CleanupTask
{
    public function __construct(
        public int $id,
        public string $userId,
        public string $kind,
        public string $objectPath,
    ) {
        if ('object' === $kind && !self::isMediaObjectPath($objectPath)) {
            throw new InvalidArgumentException('Invalid account closure media path.');
        }
        if ($id < 1 || !in_array($kind, ['sessions', 'object'], true) || ('sessions' === $kind && '' !== $objectPath) || ('object' === $kind && '' === $objectPath)) {
            throw new InvalidArgumentException('Invalid account closure cleanup task.');
        }
    }

    public static function isMediaObjectPath(string $path): bool
    {
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

        return 1 === preg_match('~^recipes/(?:original/' . $uuid . '\.(?:jpg|png|webp)|variants/' . $uuid . '/(?:thumb|medium|large)\.webp)$~D', $path);
    }

}
