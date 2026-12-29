<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\PublicRecipeCoverQuery;
use App\Recipe\Domain\Model\RecipeId;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;

final readonly class DoctrinePublicRecipeCoverQuery implements PublicRecipeCoverQuery
{
    public function __construct(private Connection $connection) {}

    public function findMediaId(RecipeId $recipeId): ?string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT r.cover_media_id::text AS cover_media_id ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE . ' AND r.id = :recipe LIMIT 1',
            ['recipe' => $recipeId->value()],
        );

        return false === $row ? null : ReadRow::nullableString($row, 'cover_media_id');
    }
}
