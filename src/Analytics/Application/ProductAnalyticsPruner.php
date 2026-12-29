<?php

declare(strict_types=1);

namespace App\Analytics\Application;

use Doctrine\DBAL\Connection;

final class ProductAnalyticsPruner
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function prune(\DateTimeImmutable $before): int
    {
        $cutoff = $before->format('Y-m-d H:i:s');
        $deleted = 0;
        do {
            $count = (int) $this->connection->executeStatement(
                <<<'SQL'
                WITH expired AS (
                    SELECT id
                    FROM product_analytics_event
                    WHERE occurred_at < :before
                    ORDER BY occurred_at, id
                    LIMIT 1000
                    FOR UPDATE
                )
                DELETE FROM product_analytics_event events
                USING expired
                WHERE events.id = expired.id
                SQL,
                ['before' => $cutoff],
            );
            $deleted += $count;
        } while ($count > 0);

        return $deleted;
    }
}
