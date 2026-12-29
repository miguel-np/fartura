<?php

declare(strict_types=1);

namespace App\Tests\Integration\Privacy;

use App\Privacy\Infrastructure\Persistence\Doctrine\DoctrineAccountClosureCleanupStore;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class AccountClosureCleanupStoreTest extends KernelTestCase
{
    public function testCleanupTasksAreTransactionalIdempotentAndOnlyVisibleForClosedAccounts(): void
    {
        self::bootKernel();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'cleanup-store-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($user);
        $manager->flush();
        $connection = $manager->getConnection();
        $store = new DoctrineAccountClosureCleanupStore($connection);
        $path = 'recipes/original/' . Uuid::v7()->toRfc4122() . '.png';

        try {
            $connection->transactional(function () use ($store, $user, $path): void {
                $store->enqueue($user->id(), [$path]);
                throw new RuntimeException('synthetic rollback');
            });
            self::fail('Expected synthetic rollback.');
        } catch (RuntimeException $exception) {
            self::assertSame('synthetic rollback', $exception->getMessage());
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :user_id', ['user_id' => $user->id()]));

        $connection->transactional(function () use ($store, $user, $path): void {
            $store->enqueue($user->id(), [$path, $path]);
            $store->enqueue($user->id(), [$path]);
        });
        self::assertSame([], $store->pending($user->id()));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :user_id', ['user_id' => $user->id()]));

        $user->deactivate();
        $manager->flush();
        $tasks = $store->pending($user->id());
        self::assertCount(2, $tasks);
        self::assertSame('sessions', $tasks[0]->kind);
        self::assertSame('', $tasks[0]->objectPath);
        self::assertSame('object', $tasks[1]->kind);
        self::assertSame($path, $tasks[1]->objectPath);
        $store->recordFailure($tasks[0]);
        self::assertSame(1, (int) $connection->fetchOne('SELECT attempts FROM account_closure_cleanup WHERE id = :id', ['id' => $tasks[0]->id]));
        self::assertSame($tasks[1]->id, $store->pending($user->id(), 1)[0]->id);
        $store->complete($tasks[0]);
        $store->complete($tasks[0]);
        self::assertCount(1, $store->pending($user->id()));
        $store->complete($tasks[1]);
        self::assertSame([], $store->pending($user->id()));
    }

    public function testEnqueueOutsideTransactionFailsClosed(): void
    {
        self::bootKernel();
        $store = new DoctrineAccountClosureCleanupStore(static::getContainer()->get(EntityManagerInterface::class)->getConnection());
        $this->expectException(\LogicException::class);
        $store->enqueue(Uuid::v7()->toRfc4122(), []);
    }
}
