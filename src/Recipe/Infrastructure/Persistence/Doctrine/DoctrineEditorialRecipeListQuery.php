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
        return $this->findRecipes($authorId);
    }

    public function findAll(): array
    {
        return $this->findRecipes(null);
    }

    /**
     * @return list<EditorialRecipeListItem>
     */
    private function findRecipes(?string $authorId): array
    {
        $authorFilter = null === $authorId ? 'WHERE r.deleted_at IS NULL' : 'WHERE r.author_id = :author_id AND r.deleted_at IS NULL';
        $parameters = ['published_status' => RecipeStatus::Published->value];
        if (null !== $authorId) {
            $parameters['author_id'] = $authorId;
        }

        /** @var list<array{id: string, author_id: string, slug: string, title: string|null, latest_status: string|null, published: int|string, es_published: int|string|null, gl_published: int|string|null, es_slug: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT
                r.id,
                r.author_id,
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
                END AS published,
                COALESCE(tr.es_published, 0) AS es_published,
                COALESCE(tr.gl_published, 0) AS gl_published,
                tr.es_slug
            FROM recipe r
            LEFT JOIN LATERAL (
                SELECT rv.id, rv.title, rv.status
                FROM recipe_version rv
                WHERE rv.recipe_id = r.id
                ORDER BY rv.version_number DESC
                LIMIT 1
            ) latest ON TRUE
            LEFT JOIN LATERAL (
                SELECT
                    MAX(CASE WHEN rl.locale = 'es' AND rl.is_published THEN 1 ELSE 0 END) AS es_published,
                    MAX(CASE WHEN rl.locale = 'gl' AND rl.is_published THEN 1 ELSE 0 END) AS gl_published,
                    MAX(CASE WHEN rl.locale = 'es' AND rl.is_published THEN rl.slug END) AS es_slug
                FROM recipe_localization rl
                WHERE rl.recipe_id = r.id
                  AND rl.version_id = latest.id
            ) tr ON TRUE
            {$authorFilter}
            ORDER BY r.id ASC
            SQL,
            $parameters,
        );

        return array_map(
            static fn(array $row): EditorialRecipeListItem => new EditorialRecipeListItem(
                id: (string) $row['id'],
                author_id: (string) $row['author_id'],
                slug: (string) $row['slug'],
                title: null === $row['title'] ? '(sin título)' : (string) $row['title'],
                latest_status: null === $row['latest_status']
                    ? null
                    : RecipeStatus::from((string) $row['latest_status']),
                published: 1 === (int) $row['published'],
                publishable: RecipeStatus::Draft->value === $row['latest_status'],
                translations: [
                    'es' => 1 === (int) $row['es_published'],
                    'gl' => 1 === (int) $row['gl_published'],
                ],
                spanish_slug: null === $row['es_slug'] ? null : (string) $row['es_slug'],
            ),
            $rows,
        );
    }
}
