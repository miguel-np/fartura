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
        return (int) $this->connection->executeStatement(
            'DELETE FROM product_analytics_event WHERE occurred_at < :before',
            ['before' => $before->format('Y-m-d H:i:s')],
        );
    }
}
