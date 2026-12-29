<?php

declare(strict_types=1);

namespace App\Tests\Integration\Analytics;

use App\Analytics\Application\ProductAnalyticsPruner;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProductAnalyticsPrunerTest extends KernelTestCase
{
    public function testMultipleBatchesKeepTheCutoffAndCanBeRepeated(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement(<<<'SQL'
                CREATE TEMP TABLE product_analytics_event (
                    id INTEGER PRIMARY KEY,
                    occurred_at TIMESTAMP NOT NULL
                ) ON COMMIT DROP
                SQL);
            $connection->executeStatement(<<<'SQL'
                INSERT INTO product_analytics_event
                SELECT i, CASE WHEN i <= 2001 THEN TIMESTAMP '2025-01-01' ELSE TIMESTAMP '2025-02-01' END
                FROM generate_series(1, 2002) i
                SQL);

            $pruner = new ProductAnalyticsPruner($connection);
            $cutoff = new DateTimeImmutable('2025-02-01');
            self::assertSame(2001, $pruner->prune($cutoff));
            self::assertSame(0, $pruner->prune($cutoff));
            self::assertSame([2002], array_map('intval', $connection->fetchFirstColumn('SELECT id FROM product_analytics_event')));
        } finally {
            $connection->rollBack();
        }
    }
}
