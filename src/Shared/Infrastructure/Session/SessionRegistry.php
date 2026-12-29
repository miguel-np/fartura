<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

use Redis;
use RuntimeException;

/** Keeps opaque session handles separate from Symfony's raw session identifiers. */
class SessionRegistry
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

        $sameOwner = null !== $existing && $existing['user_id'] === $userId;
        $handle = $sameOwner ? $existing['handle'] : bin2hex(random_bytes(18));
        $createdAt = $sameOwner ? $existing['created_at'] : gmdate(DATE_ATOM);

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
            $sessionId = $this->redis->get($this->handleKey($userId, $handle));
            if (false === $sessionId || !is_string($sessionId)) {
                $this->redis->sRem($this->userKey($userId), $handle);
                continue;
            }

            $metadata = $this->decode($this->redis->get($this->metaKey($sessionId)));
            if (
                null === $metadata
                || $metadata['user_id'] !== $userId
                || !$this->redis->exists($this->sessionPrefix . $sessionId)
            ) {
                $this->redis->sRem($this->userKey($userId), $handle);
                $this->redis->del($this->handleKey($userId, $handle));
                if (null !== $metadata && $metadata['user_id'] === $userId) {
                    $this->redis->del($this->metaKey($sessionId));
                }
                continue;
            }

            $sessions[] = [
                'handle' => $handle,
                'device' => $metadata['device'],
                'created_at' => $metadata['created_at'],
                'last_seen_at' => $metadata['last_seen_at'],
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
        if (null === $metadata || $metadata['user_id'] !== $userId) {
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

    public function revokeAllForClosure(string $userId): void
    {
        $handles = $this->redis->sMembers($this->userKey($userId));
        if (!is_array($handles)) {
            throw new RuntimeException('Session registry could not be read.');
        }

        foreach ($handles as $handle) {
            $handleKey = $this->handleKey($userId, $handle);
            $sessionId = $this->redis->get($handleKey);
            if (!is_string($sessionId)) {
                if (0 !== $this->redis->exists($handleKey)) {
                    throw new RuntimeException('Session registry handle could not be read.');
                }
                $this->assertRegistryWrite($this->redis->sRem($this->userKey($userId), $handle));

                continue;
            }

            $metaKey = $this->metaKey($sessionId);
            $metadata = $this->decode($this->redis->get($metaKey));
            if (null !== $metadata && $metadata['user_id'] === $userId) {
                $this->sessionHandler->destroy($sessionId);
                if (0 !== $this->redis->exists($this->sessionPrefix . $sessionId)) {
                    throw new RuntimeException('Session could not be invalidated in storage.');
                }
                $this->assertRegistryWrite($this->redis->del($metaKey));
            } elseif (0 !== $this->redis->exists($metaKey) && null === $metadata) {
                throw new RuntimeException('Session registry metadata could not be verified.');
            }

            // Never destroy another account's raw session if a stale handle points there.
            $this->assertRegistryWrite($this->redis->del($handleKey));
            $this->assertRegistryWrite($this->redis->sRem($this->userKey($userId), $handle));
        }

        if ([] !== $this->redis->sMembers($this->userKey($userId))) {
            throw new RuntimeException('Session registry cleanup remains pending.');
        }
    }

    private function assertRegistryWrite(mixed $result): void
    {
        if (!is_int($result)) {
            throw new RuntimeException('Session registry cleanup could not be persisted.');
        }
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

    /** @return array{handle: string, user_id: string, created_at: string, last_seen_at: string, device: string}|null */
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

        if (!is_array($decoded)
            || !is_string($decoded['handle'] ?? null)
            || !is_string($decoded['user_id'] ?? null)
            || !is_string($decoded['created_at'] ?? null)
            || !is_string($decoded['last_seen_at'] ?? null)
            || !is_string($decoded['device'] ?? null)
        ) {
            return null;
        }

        return [
            'handle' => $decoded['handle'],
            'user_id' => $decoded['user_id'],
            'created_at' => $decoded['created_at'],
            'last_seen_at' => $decoded['last_seen_at'],
            'device' => $decoded['device'],
        ];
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
