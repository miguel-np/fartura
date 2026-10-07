<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Redis;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

#[AsEventListener(event: 'kernel.response', method: 'onResponse')]
final class HttpMetricsSubscriber
{
    public function __construct(private readonly Redis $redis) {}

    public function onResponse(ResponseEvent $event): void
    {
        try {
            $statusClass = intdiv($event->getResponse()->getStatusCode(), 100);
            if ($statusClass < 1 || $statusClass > 5) {
                return;
            }

            $this->redis->incr(sprintf('fartura:metrics:http:%dxx', $statusClass));
        } catch (\Throwable) {
            // Metrics must never affect the HTTP response.
        }
    }
}
