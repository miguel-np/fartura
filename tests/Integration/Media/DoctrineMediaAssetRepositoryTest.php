<?php

declare(strict_types=1);

namespace App\Tests\Integration\Media;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Domain\Model\MediaAsset;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DoctrineMediaAssetRepositoryTest extends KernelTestCase
{
    public function testClaimReturnsOnlyStalePendingAssetsOnceWithStringIds(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $em->persist(new UserRecord($userId, 'media-claim-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder'));
        $em->flush();
        $assets = $container->get(MediaAssetRepository::class);
        $stale = Uuid::v7()->toRfc4122();
        $fresh = Uuid::v7()->toRfc4122();
        $locked = Uuid::v7()->toRfc4122();
        foreach ([$stale, $fresh, $locked] as $id) {
            $assets->save(MediaAsset::pending($id, $userId, 'recipes/original/' . $id . '.png', 'image/png', 10, 10, 100));
        }
        $connection = $em->getConnection();
        $connection->executeStatement("UPDATE media_asset SET updated_at = '2000-01-01 00:00:00' WHERE id IN (:stale, :locked)", ['stale' => $stale, 'locked' => $locked]);
        $cutoff = new DateTimeImmutable('-1 day');
        $other = DriverManager::getConnection($connection->getParams());
        $other->beginTransaction();
        try {
            self::assertSame($locked, $other->fetchOne('SELECT id FROM media_asset WHERE id = :id FOR UPDATE', ['id' => $locked]));
            $ids = $assets->claimStalePendingIds($cutoff, 500);
            self::assertContains($stale, $ids);
            self::assertNotContains($fresh, $ids);
            self::assertNotContains($locked, $ids);
            foreach ($ids as $id) {
                self::assertIsString($id);
            }
            self::assertSame('pending', $connection->fetchOne('SELECT status FROM media_asset WHERE id = :id', ['id' => $stale]));
            self::assertNotContains($stale, $assets->claimStalePendingIds($cutoff, 500));
        } finally {
            $other->rollBack();
            $other->close();
        }

        $recovered = $assets->claimStalePendingIds($cutoff, 500);
        self::assertContains($locked, $recovered);
        self::assertNotContains($stale, $recovered);
        self::assertNotContains($locked, $assets->claimStalePendingIds($cutoff, 500));
    }
}
