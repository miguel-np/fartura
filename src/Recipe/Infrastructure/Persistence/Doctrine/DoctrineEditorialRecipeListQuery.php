<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\EditorialRecipeListQuery;
use App\Recipe\Application\ReadModel\EditorialRecipeListItem;
use App\Recipe\Domain\Model\RecipeStatus;
use Doctrine\DBAL\Connection;

final class DoctrineEditorialRecipeListQuery implements EditorialRecipeListQuery
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function findByAuthor(string $authorId): array
    {
        /** @var list<array{id: string, slug: string, title: string|null, latest_status: string|null, published: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            WITH latest_version AS (
                SELECT DISTINCT ON (recipe_id)
                    recipe_id,
                    title,
                    status
                FROM recipe_version
                ORDER BY recipe_id, version_number DESC
            )
            SELECT
                r.id,
                r.slug,
                latest.title,
                latest.status AS latest_status,
                CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM recipe_version published_version
                        WHERE published_version.recipe_id = r.id
                          AND published_version.status = :published_status
                    ) THEN 1
                    ELSE 0
                END AS published
            FROM recipe r
            LEFT JOIN latest_version latest ON latest.recipe_id = r.id
            WHERE r.author_id = :author_id
            ORDER BY r.id ASC
            SQL,
            [
                'published_status' => RecipeStatus::Published->value,
                'author_id' => $authorId,
            ],
        );

        return array_map(
            static fn (array $row): EditorialRecipeListItem => new EditorialRecipeListItem(
                id: (string) $row['id'],
                slug: (string) $row['slug'],
                title: null === $row['title'] ? '(sin título)' : (string) $row['title'],
                latestStatus: null === $row['latest_status']
                    ? null
                    : RecipeStatus::from((string) $row['latest_status']),
                published: 1 === (int) $row['published'],
                publishable: RecipeStatus::Draft->value === $row['latest_status'],
            ),
            $rows,
        );
    }
}
