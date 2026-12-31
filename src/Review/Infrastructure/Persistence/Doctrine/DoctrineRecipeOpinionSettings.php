<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Port\RecipeOpinionSettings;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class DoctrineRecipeOpinionSettings implements RecipeOpinionSettings
{
    public function __construct(private Connection $connection) {}

    public function isOpen(string $recipeId): bool
    {
        return true === $this->state('SELECT comments_enabled FROM recipe WHERE id = :id AND deleted_at IS NULL', ['id' => $recipeId]);
    }

    public function lockState(string $recipeId): ?bool
    {
        return $this->state('SELECT comments_enabled FROM recipe WHERE id = :id AND deleted_at IS NULL FOR UPDATE', ['id' => $recipeId]);
    }

    public function ownedState(string $recipeId, string $ownerId): ?bool
    {
        return $this->state('SELECT comments_enabled FROM recipe WHERE id = :id AND author_id = :owner AND deleted_at IS NULL', ['id' => $recipeId, 'owner' => $ownerId]);
    }

    public function setOwned(string $recipeId, string $ownerId, bool $enabled): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE recipe SET comments_enabled = :enabled WHERE id = :id AND author_id = :owner AND deleted_at IS NULL',
            ['id' => $recipeId, 'owner' => $ownerId, 'enabled' => $enabled],
            ['enabled' => ParameterType::BOOLEAN],
        );
    }

    /** @param array<string, string> $parameters */
    private function state(string $sql, array $parameters): ?bool
    {
        $row = $this->connection->fetchAssociative($sql, $parameters);

        return false === $row ? null : ReadRow::boolean($row, 'comments_enabled');
    }
}
