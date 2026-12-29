<?php

declare(strict_types=1);

namespace App\Shared\Security;

/** Accepts only an origin-relative navigation target, never a new authority. */
final class LocalReturnPath
{
    public static function sanitize(mixed $value): string
    {
        if (!is_string($value)
            || !str_starts_with($value, '/')
            || str_starts_with($value, '//')
            || str_contains($value, '\\')
            || 1 === preg_match('/[\x00-\x20\x7f]/', $value)
            || 1 === preg_match('~^/(?:%2f|%5c)~i', $value)
        ) {
            return '/';
        }

        return $value;
    }

    private function __construct() {}
}
