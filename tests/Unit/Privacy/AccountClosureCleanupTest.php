<?php

declare(strict_types=1);

namespace App\Tests\Unit\Privacy;

use App\Media\Application\Port\ObjectStorage;
use App\Privacy\Application\Closure\AccountClosureCleanup;
use App\Privacy\Application\Closure\AccountClosureCleanupStore;
use App\Privacy\Application\Closure\AccountSessionRevoker;
use App\Privacy\Application\Closure\CleanupTask;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class AccountClosureCleanupTest extends TestCase
{
    public function testFailedObjectDeletionRemainsPendingAndOtherTasksContinue(): void
    {
        $object = new CleanupTask(1, 'synthetic-owner', 'object', 'recipes/original/00000000-0000-7000-8000-000000000001.png');
        $session = new CleanupTask(2, 'synthetic-owner', 'sessions', '');
        $store = $this->createMock(AccountClosureCleanupStore::class);
        $store->expects(self::exactly(2))->method('pending')->with('synthetic-owner', 100)->willReturnOnConsecutiveCalls([$object, $session], [$object]);
        $store->expects(self::once())->method('recordFailure')->with($object);
        $completed = [];
        $store->expects(self::exactly(2))->method('complete')->willReturnCallback(static function (CleanupTask $task) use (&$completed): void {
            $completed[] = $task->id;
        });
        $attempts = 0;
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::exactly(2))->method('delete')->with($object->objectPath)->willReturnCallback(static function () use (&$attempts): void {
            if (1 === ++$attempts) {
                throw new RuntimeException('synthetic storage outage');
            }
        });
        $sessions = $this->createMock(AccountSessionRevoker::class);
        $sessions->expects(self::once())->method('revokeAll')->with('synthetic-owner');

        $cleanup = new AccountClosureCleanup($store, $storage, $sessions, new NullLogger());
        $first = $cleanup->process('synthetic-owner');
        self::assertSame(1, $first->completed);
        self::assertSame(1, $first->failed);
        self::assertSame([2], $completed);
        $second = $cleanup->process('synthetic-owner');
        self::assertSame(1, $second->completed);
        self::assertSame(0, $second->failed);
        self::assertSame([2, 1], $completed);
    }

    public function testMalformedMediaPathIsRejectedBeforeCleanup(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CleanupTask(1, 'synthetic-owner', 'object', 'recipes/original/../../other.png');
    }

}
