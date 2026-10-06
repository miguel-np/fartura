<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

use Redis;

/** Keeps opaque session handles separate from Symfony's raw session identifiers. */
final class SessionRegistry
{
    public function __construct(
        private readonly Redis $redis,
        private readonly RedisSessionHandler $sessionHandler,
        private readonly string $prefix,
        private readonly string $sessionPrefix,
        private readonly int $ttl = 1440,
    ) {}

    public function register(string $sessionId, string $userId, ?string $userAgent): string
    {
        $metaKey = $this->metaKey($sessionId);
        $existing = $this->decode($this->redis->get($metaKey));

        $handle = is_array($existing) && isset($existing['handle'], $existing['user_id']) && $existing['user_id'] === $userId
            ? (string) $existing['handle']
            : bin2hex(random_bytes(18));

        $createdAt = is_array($existing) && isset($existing['created_at'])
            ? (string) $existing['created_at']
            : gmdate(DATE_ATOM);

        $metadata = [
            'handle' => $handle,
            'user_id' => $userId,
            'created_at' => $createdAt,
            'last_seen_at' => gmdate(DATE_ATOM),
            'device' => $this->deviceLabel($userAgent),
        ];

        $this->redis->setEx($metaKey, $this->ttl, json_encode($metadata, JSON_THROW_ON_ERROR));
        $this->redis->setEx($this->handleKey($userId, $handle), $this->ttl, $sessionId);
        $this->redis->sAdd($this->userKey($userId), $handle);
        $this->redis->expire($this->userKey($userId), $this->ttl);

        return $handle;
    }

    /**
     * @return list<array{handle:string,device:string,created_at:string,last_seen_at:string,current:bool}>
     */
    public function list(string $userId, ?string $currentSessionId = null): array
    {
        $handles = $this->redis->sMembers($this->userKey($userId));
        if (!is_array($handles)) {
            return [];
        }

        $sessions = [];
        foreach ($handles as $handle) {
            $handle = (string) $handle;
            $sessionId = $this->redis->get($this->handleKey($userId, $handle));
            if (false === $sessionId || !is_string($sessionId)) {
                $this->redis->sRem($this->userKey($userId), $handle);
                continue;
            }

            $metadata = $this->decode($this->redis->get($this->metaKey($sessionId)));
            if (
                !is_array($metadata)
                || ($metadata['user_id'] ?? null) !== $userId
                || !$this->redis->exists($this->sessionPrefix . $sessionId)
            ) {
                $this->redis->sRem($this->userKey($userId), $handle);
                $this->redis->del($this->handleKey($userId, $handle), $this->metaKey($sessionId));
                continue;
            }

            $sessions[] = [
                'handle' => $handle,
                'device' => (string) ($metadata['device'] ?? 'Dispositivo desconocido'),
                'created_at' => (string) ($metadata['created_at'] ?? ''),
                'last_seen_at' => (string) ($metadata['last_seen_at'] ?? ''),
                'current' => null !== $currentSessionId && hash_equals($currentSessionId, $sessionId),
            ];
        }

        usort($sessions, static fn(array $left, array $right): int => strcmp($right['last_seen_at'], $left['last_seen_at']));

        return $sessions;
    }

    public function revoke(string $userId, string $handle): bool
    {
        $handleKey = $this->handleKey($userId, $handle);
        $sessionId = $this->redis->get($handleKey);
        if (false === $sessionId || !is_string($sessionId)) {
            $this->redis->sRem($this->userKey($userId), $handle);

            return false;
        }

        $metadata = $this->decode($this->redis->get($this->metaKey($sessionId)));
        if (!is_array($metadata) || ($metadata['user_id'] ?? null) !== $userId) {
            $this->redis->del($handleKey);
            $this->redis->sRem($this->userKey($userId), $handle);

            return false;
        }

        $this->sessionHandler->destroy($sessionId);
        $this->redis->del($handleKey, $this->metaKey($sessionId));
        $this->redis->sRem($this->userKey($userId), $handle);

        return true;
    }

    public function revokeAll(string $userId, ?string $exceptSessionId = null): int
    {
        $handles = $this->redis->sMembers($this->userKey($userId));
        if (!is_array($handles)) {
            return 0;
        }

        $revoked = 0;
        foreach ($handles as $handle) {
            $handle = (string) $handle;
            $sessionId = $this->redis->get($this->handleKey($userId, $handle));
            if (false === $sessionId || !is_string($sessionId)) {
                $this->redis->sRem($this->userKey($userId), $handle);
                continue;
            }

            if (null !== $exceptSessionId && hash_equals($exceptSessionId, $sessionId)) {
                continue;
            }

            if ($this->revoke($userId, $handle)) {
                ++$revoked;
            }
        }

        return $revoked;
    }

    private function metaKey(string $sessionId): string
    {
        return $this->prefix . 'meta:' . $sessionId;
    }

    private function userKey(string $userId): string
    {
        return $this->prefix . 'user:' . $userId;
    }

    private function handleKey(string $userId, string $handle): string
    {
        return $this->prefix . 'handle:' . $userId . ':' . $handle;
    }

    /** @return array<string,mixed>|null */
    private function decode(mixed $value): ?array
    {
        if (!is_string($value)) {
            return null;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function deviceLabel(?string $userAgent): string
    {
        $ua = strtolower($userAgent ?? '');
        $browser = match (true) {
            str_contains($ua, 'edg/') => 'Edge',
            str_contains($ua, 'firefox/') => 'Firefox',
            str_contains($ua, 'chrome/') => 'Chrome',
            str_contains($ua, 'safari/') => 'Safari',
            default => 'Navegador',
        };

        $os = match (true) {
            str_contains($ua, 'iphone') || str_contains($ua, 'ipad') => 'iOS',
            str_contains($ua, 'android') => 'Android',
            str_contains($ua, 'windows') => 'Windows',
            str_contains($ua, 'mac os') => 'macOS',
            str_contains($ua, 'linux') => 'Linux',
            default => 'otro sistema',
        };

        $kind = str_contains($ua, 'mobile') || str_contains($ua, 'android') || str_contains($ua, 'iphone') || str_contains($ua, 'ipad')
            ? 'móvil'
            : 'escritorio';

        return sprintf('%s · %s · %s', $browser, $os, $kind);
    }
}
