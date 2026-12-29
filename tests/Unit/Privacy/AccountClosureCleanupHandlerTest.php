<?php

declare(strict_types=1);

namespace App\Tests\Unit\Privacy;

use App\Media\Application\Port\ObjectStorage;
use App\Privacy\Application\Closure\AccountClosureCleanup;
use App\Privacy\Application\Closure\AccountClosureCleanupDispatcher;
use App\Privacy\Application\Closure\AccountClosureCleanupMessage;
use App\Privacy\Application\Closure\AccountClosureCleanupStore;
use App\Privacy\Application\Closure\AccountSessionRevoker;
use App\Privacy\Application\Closure\CleanupTask;
use App\Privacy\UI\Message\AccountClosureCleanupHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class AccountClosureCleanupHandlerTest extends TestCase
{
    public function testFullBatchSchedulesContinuation(): void
    {
        $tasks = [];
        for ($number = 1; $number <= 25; ++$number) {
            $tasks[] = new CleanupTask($number, 'synthetic-owner', 'object', sprintf('recipes/original/00000000-0000-7000-8000-%012d.png', $number));
        }

        $store = $this->createMock(AccountClosureCleanupStore::class);
        $store->expects(self::once())->method('pending')->with('synthetic-owner', 25)->willReturn($tasks);
        $store->expects(self::exactly(25))->method('complete');
        $store->expects(self::never())->method('recordFailure');
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::exactly(25))->method('delete');
        $dispatcher = $this->createMock(AccountClosureCleanupDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('synthetic-owner');

        $cleanup = new AccountClosureCleanup($store, $storage, $this->createStub(AccountSessionRevoker::class), new NullLogger());
        (new AccountClosureCleanupHandler($cleanup, $dispatcher))->__invoke(new AccountClosureCleanupMessage('synthetic-owner'));
    }

    public function testFailedTaskSignalsRetryWithoutDiscardingTheObligation(): void
    {
        $task = new CleanupTask(1, 'synthetic-owner', 'sessions', '');
        $store = $this->createMock(AccountClosureCleanupStore::class);
        $store->expects(self::once())->method('pending')->with('synthetic-owner', 25)->willReturn([$task]);
        $store->expects(self::never())->method('complete');
        $store->expects(self::once())->method('recordFailure')->with($task);
        $sessions = $this->createMock(AccountSessionRevoker::class);
        $sessions->expects(self::once())->method('revokeAll')->willThrowException(new RuntimeException('synthetic Redis outage'));
        $dispatcher = $this->createMock(AccountClosureCleanupDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cleanup = new AccountClosureCleanup($store, $this->createStub(ObjectStorage::class), $sessions, new NullLogger());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Account closure cleanup retains pending tasks.');
        (new AccountClosureCleanupHandler($cleanup, $dispatcher))->__invoke(new AccountClosureCleanupMessage('synthetic-owner'));
    }
}
