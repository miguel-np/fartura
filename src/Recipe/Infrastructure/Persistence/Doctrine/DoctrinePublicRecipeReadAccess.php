<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Security\PublicRecipeReadAccess;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrinePublicRecipeReadAccess implements PublicRecipeReadAccess
{
    public function __construct(private Connection $connection) {}

    public function canRead(string $recipeId): bool
    {
        if (!Uuid::isValid($recipeId)) {
            return false;
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1 ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE . ' AND r.id = :recipe LIMIT 1',
            ['recipe' => $recipeId],
        );
    }
}
