<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

final class RedisSessionHandler implements \SessionHandlerInterface
{
    public function __construct(
        private readonly \Redis $redis,
        private readonly string $prefix,
        private readonly int $ttl = 1440,
    ) {}

    public function open(string $path, string $name): bool
    {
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

        return $value;
    }

    public function write(string $id, string $data): bool
    {
        return $this->redis->setEx($this->key($id), $this->ttl, $data);
    }

    public function destroy(string $id): bool
    {
        return 0 < $this->redis->del($this->key($id));
    }

    public function gc(int $maxLifetime): int
    {
        return 0;
    }

    private function key(string $id): string
    {
        return $this->prefix . $id;
    }
}
