<?php

declare(strict_types=1);

namespace App\Tests\Integration\Privacy;

use App\Privacy\Infrastructure\Session\RegistryAccountSessionRevoker;
use App\Shared\Infrastructure\Session\RedisSessionHandler;
use App\Shared\Infrastructure\Session\SessionRegistry;
use Redis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class AccountClosureSessionCleanupTest extends KernelTestCase
{
    public function testSessionCleanupIsIdempotentAndDoesNotAffectOtherOwners(): void
    {
        self::bootKernel();
        $registry = static::getContainer()->get(SessionRegistry::class);
        $handler = static::getContainer()->get(RedisSessionHandler::class);
        $user = Uuid::v7()->toRfc4122();
        $other = Uuid::v7()->toRfc4122();
        $session = bin2hex(random_bytes(24));
        $otherSession = bin2hex(random_bytes(24));

        try {
            self::assertTrue($handler->write($session, 'synthetic account'));
            self::assertTrue($handler->write($otherSession, 'synthetic other'));
            $registry->register($session, $user, null);
            $registry->register($otherSession, $other, null);
            // A stale registry handle must never revoke a session owned by another user.
            $redis = static::getContainer()->get(Redis::class);
            $staleHandle = bin2hex(random_bytes(18));
            $staleKey = 'fartura_session_registry:handle:' . $user . ':' . $staleHandle;
            self::assertTrue($redis->setEx($staleKey, 1440, $otherSession));
            $redis->sAdd('fartura_session_registry:user:' . $user, $staleHandle);
            $revoker = new RegistryAccountSessionRevoker($registry);
            $revoker->revokeAll($user);
            $revoker->revokeAll($user);

            self::assertSame('', $handler->read($session));
            self::assertSame([], $registry->list($user));
            self::assertSame('synthetic other', $handler->read($otherSession));
            self::assertCount(1, $registry->list($other));
            self::assertSame(0, $redis->exists($staleKey));
        } finally {
            $registry->revokeAll($user);
            $registry->revokeAll($other);
            $handler->destroy($session);
            $handler->destroy($otherSession);
        }
    }
}
