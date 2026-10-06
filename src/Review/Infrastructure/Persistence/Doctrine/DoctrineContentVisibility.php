<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Shared\Security\PublicContentVisibility;
use Doctrine\DBAL\Connection;

final readonly class DoctrineContentVisibility implements PublicContentVisibility
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function isVisible(string $targetType, string $targetId): bool
    {
        return false === $this->connection->fetchOne(
            "SELECT 1
             FROM content_moderation
             WHERE target_type = :target_type
               AND target_id = :target_id
               AND visibility = 'hidden'",
            [
                'target_type' => $targetType,
                'target_id' => $targetId,
            ],
        );
    }
}
