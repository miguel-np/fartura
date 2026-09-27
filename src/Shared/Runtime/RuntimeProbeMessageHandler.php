<?php

declare(strict_types=1);

namespace App\Shared\Runtime;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Cache\CacheInterface;

#[AsMessageHandler]
final readonly class RuntimeProbeMessageHandler
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function __invoke(RuntimeProbeMessage $message): void
    {
        $this->cache->get(
            'fartura.runtime_probe.' . $message->token,
            static fn(): string => $message->token,
        );
    }
}
