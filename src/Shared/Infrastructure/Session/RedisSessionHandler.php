<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

final class RedisSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    /** @var array<string, true> */
    private array $readExisting = [];

    public function __construct(
        private readonly \Redis $redis,
        private readonly string $prefix,
        private readonly int $ttl = 1440,
    ) {}

    public function open(string $path, string $name): bool
    {
        $this->readExisting = [];

        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $value = $this->redis->get($this->key($id));

        if (false === $value) {
            return '';
        }
        if (!is_string($value)) {
            throw new \RuntimeException('Invalid session storage response.');
        }

        $this->readExisting[$id] = true;

        return $value;
    }

    public function write(string $id, string $data): bool
    {
        // Serialize persistence with revocation. A request that read an existing ID
        // must not restore it after deletion or expiration, even if the marker expires.
        $result = $this->redis->eval(<<<'LUA'
            if redis.call('EXISTS', KEYS[2]) == 1 then return 1 end
            if ARGV[3] == '1' and redis.call('EXISTS', KEYS[1]) == 0 then return 1 end
            redis.call('SET', KEYS[1], ARGV[1], 'EX', ARGV[2])
            return 1
            LUA, [$this->key($id), $this->revocationKey($id), $data, (string) $this->ttl, isset($this->readExisting[$id]) ? '1' : '0'], 2);

        // A dropped stale write is a successful no-op, not a PHP session storage failure.
        return 1 === $result;
    }

    public function destroy(string $id): bool
    {
        return 0 < $this->redis->del($this->key($id));
    }

    public function revoke(string $id): void
    {
        $result = $this->redis->eval(<<<'LUA'
            redis.call('SET', KEYS[2], '1', 'EX', ARGV[1])
            redis.call('DEL', KEYS[1])
            return 1
            LUA, [$this->key($id), $this->revocationKey($id), (string) $this->ttl], 2);
        if (1 !== $result) {
            throw new \RuntimeException('Session revocation could not be persisted.');
        }
    }

    public function validateId(string $id): bool
    {
        return 1 === $this->redis->exists($this->key($id));
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }

    public function gc(int $maxLifetime): int
    {
        return 0;
    }

    private function revocationKey(string $id): string
    {
        return $this->prefix . 'revoked:' . $id;
    }

    private function key(string $id): string
    {
        return $this->prefix . $id;
    }
}
