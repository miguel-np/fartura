<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Infrastructure\Session\RedisSessionHandler;
use App\Shared\Infrastructure\Session\SessionRegistry;
use Redis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class SessionRevocationRaceTest extends KernelTestCase
{
    public function testIndividuallyRevokedSessionCannotBeRestoredByLateWrite(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(SessionRegistry::class);
        $handler = self::getContainer()->get(RedisSessionHandler::class);
        $owner = Uuid::v7()->toRfc4122();
        $session = bin2hex(random_bytes(24));
        $otherSession = bin2hex(random_bytes(24));
        try {
            self::assertTrue($handler->write($session, 'synthetic authenticated session'));
            self::assertTrue($handler->write($otherSession, 'synthetic other session'));
            $handle = $registry->register($session, $owner, null);
            $registry->register($otherSession, $owner, null);

            // An in-flight request has already read its session before a second request revokes it.
            $lateData = $handler->read($session);
            self::assertSame('synthetic authenticated session', $lateData);
            self::assertTrue($registry->revoke($owner, $handle));
            self::assertSame('', $handler->read($session));
            self::assertTrue($handler->write($session, $lateData));
            self::assertFalse($handler->validateId($session));
            // A second handler that did not read the previous value also respects the revocation marker.
            $otherRequest = new RedisSessionHandler(self::getContainer()->get(Redis::class), 'fartura_session:');
            self::assertTrue($otherRequest->write($session, $lateData));
            self::assertFalse($otherRequest->validateId($session));

            self::assertSame('', $handler->read($session));
            self::assertSame('synthetic other session', $handler->read($otherSession));
        } finally {
            $registry->revokeAll($owner);
            $handler->destroy($session);
            $handler->destroy($otherSession);
        }
    }
    public function testExpiredOrRotatedSessionCannotBeRestoredByTimestampRefresh(): void
    {
        self::bootKernel();
        $handler = self::getContainer()->get(RedisSessionHandler::class);
        $redis = self::getContainer()->get(Redis::class);
        $session = bin2hex(random_bytes(24));
        $fresh = bin2hex(random_bytes(24));
        try {
            self::assertFalse($handler->validateId($session));
            self::assertTrue($handler->write($session, 'synthetic original'));
            self::assertTrue($handler->validateId($session));
            $data = $handler->read($session);
            self::assertTrue($handler->updateTimestamp($session, $data));
            self::assertSame('synthetic original', $handler->read($session));
            self::assertTrue($redis->expire('fartura_session:' . $session, 0));
            self::assertTrue($handler->updateTimestamp($session, $data));
            self::assertFalse($handler->validateId($session));
            self::assertSame('', $handler->read($session));
            self::assertTrue($handler->write($fresh, 'synthetic new session'));
            self::assertTrue($handler->validateId($fresh));
            self::assertSame('synthetic new session', $handler->read($fresh));
        } finally {
            $handler->destroy($session);
            $handler->destroy($fresh);
        }
    }
}
