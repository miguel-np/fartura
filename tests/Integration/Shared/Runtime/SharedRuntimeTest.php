<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Runtime;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Contracts\Cache\CacheInterface;

final class SharedRuntimeTest extends KernelTestCase
{
    public function testRedisBackedApplicationCacheIsSharedByTheKernel(): void
    {
        self::bootKernel();

        /** @var CacheInterface $cache */
        $cache = self::getContainer()->get('cache.app');
        $key = 'integration.shared-runtime.' . bin2hex(random_bytes(8));

        self::assertTrue($cache->get($key, static fn(): bool => true));
        self::assertTrue($cache->delete($key));
    }

    public function testAsyncMessengerTransportUsesTheConfiguredPostgresqlQueue(): void
    {
        self::bootKernel();

        /** @var TransportInterface $transport */
        $transport = self::getContainer()->get('messenger.transport.async');
        $envelope = $transport->send(new Envelope(new RuntimeProbeMessage('runtime')));

        $received = $transport->get();

        self::assertCount(1, $received);
        self::assertNotSame($envelope->getMessage(), $received[0]->getMessage());
        self::assertInstanceOf(RuntimeProbeMessage::class, $received[0]->getMessage());
        self::assertSame('runtime', $received[0]->getMessage()->value);

        $transport->ack($received[0]);
        self::assertSame([], $transport->get());
    }
}

final readonly class RuntimeProbeMessage
{
    public function __construct(public string $value) {}
}
