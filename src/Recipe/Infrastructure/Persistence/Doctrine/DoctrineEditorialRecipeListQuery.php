<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\EditorialRecipeListItem;
use App\Recipe\Application\Query\EditorialRecipeListQuery;
use App\Recipe\Domain\Model\RecipeStatus;
use Doctrine\DBAL\Connection;

final class DoctrineEditorialRecipeListQuery implements EditorialRecipeListQuery
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function forAuthor(string $authorId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.id,
                    r.slug,
                    latest.title,
                    latest.status AS latest_status,
                    EXISTS (
                        SELECT 1
                        FROM recipe_version published
                        WHERE published.recipe_id = r.id
                          AND published.status = :published_status
                    ) AS published,
                    CASE WHEN latest.status = :draft_status THEN 1 ELSE 0 END AS publishable
             FROM recipe r
             LEFT JOIN recipe_version latest
               ON latest.recipe_id = r.id
              AND latest.version_number = (
                  SELECT MAX(latest_version.version_number)
                  FROM recipe_version latest_version
                  WHERE latest_version.recipe_id = r.id
              )
             WHERE r.author_id = :author_id
             ORDER BY r.id ASC',
            [
                'author_id' => $authorId,
                'published_status' => RecipeStatus::Published->value,
                'draft_status' => RecipeStatus::Draft->value,
            ],
        );

        return array_map(
            static fn(array $row): EditorialRecipeListItem => new EditorialRecipeListItem(
                (string) $row['id'],
                (string) $row['slug'],
                (string) ($row['title'] ?? '(sin título)'),
                null !== $row['latest_status'] ? (string) $row['latest_status'] : null,
                self::toBool($row['published']),
                self::toBool($row['publishable']),
            ),
            $rows,
        );
    }

    private static function toBool(mixed $value): bool
    {
        return true === $value || 1 === $value || '1' === $value || 't' === $value;
    }
}
