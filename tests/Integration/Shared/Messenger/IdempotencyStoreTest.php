<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messenger;

use App\Shared\Messenger\IdempotencyStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class IdempotencyStoreTest extends KernelTestCase
{
    public function testDuplicateCompletedDeliveryIsSkippedAndFailedReplayKeepsCorrelation(): void
    {
        self::bootKernel();

        $store = self::getContainer()->get(IdempotencyStore::class);
        $connection = self::getContainer()->get(Connection::class);

        $completedKey = 'test:completed:' . bin2hex(random_bytes(8));
        $failedKey = 'test:failed:' . bin2hex(random_bytes(8));

        $first = $store->claim($completedKey, 'App\\Tests\\Messenger\\CompletedMessage');
        self::assertNotNull($first);
        self::assertSame(1, $first->attempt);

        self::assertNull(
            $store->claim($completedKey, 'App\\Tests\\Messenger\\CompletedMessage'),
        );

        $store->complete($completedKey);

        self::assertNull(
            $store->claim($completedKey, 'App\\Tests\\Messenger\\CompletedMessage'),
        );

        $failed = $store->claim($failedKey, 'App\\Tests\\Messenger\\RetryableMessage');
        self::assertNotNull($failed);
        self::assertSame(1, $failed->attempt);

        $store->fail($failedKey, 'temporary failure');

        self::assertSame(
            'unknown_error',
            $connection->fetchOne(
                'SELECT last_error FROM messenger_idempotency WHERE idempotency_key = :key',
                ['key' => $failedKey],
            ),
            'Free-form exception text must never be persisted.',
        );

        $replay = $store->claim($failedKey, 'App\\Tests\\Messenger\\RetryableMessage');
        self::assertNotNull($replay);
        self::assertSame(2, $replay->attempt);
        self::assertSame($failed->correlationId, $replay->correlationId);
        self::assertNotSame($failed->attemptId, $replay->attemptId);

        $leaseKey = 'test:lease:' . bin2hex(random_bytes(8));
        $lease = $store->claim($leaseKey, 'App\\Tests\\Messenger\\LeaseMessage');
        self::assertNotNull($lease);

        $connection->executeStatement(
            'UPDATE messenger_idempotency SET locked_until = :expired WHERE idempotency_key = :key',
            [
                'expired' => new \DateTimeImmutable('-1 minute'),
                'key' => $leaseKey,
            ],
            [
                'expired' => Types::DATETIME_IMMUTABLE,
            ],
        );

        $leaseReplay = $store->claim($leaseKey, 'App\\Tests\\Messenger\\LeaseMessage');
        self::assertNotNull($leaseReplay);
        self::assertSame(2, $leaseReplay->attempt);
        self::assertSame($lease->correlationId, $leaseReplay->correlationId);
        self::assertNotSame($lease->attemptId, $leaseReplay->attemptId);
    }
}
