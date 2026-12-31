<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\EditorialRecipeListQuery;
use App\Recipe\Application\ReadModel\EditorialRecipeListItem;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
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
        $authorFilter = null === $authorId ? 'WHERE editorial.deleted_at IS NULL' : 'WHERE editorial.author_id = :author_id AND editorial.deleted_at IS NULL';
        $publicFrom = PublicRecipeReadRelation::FROM;
        $publicVisible = PublicRecipeReadRelation::VISIBLE;
        $parameters = ['published_status' => RecipeStatus::Published->value];
        if (null !== $authorId) {
            $parameters['author_id'] = $authorId;
        }

        /** @var list<array{id: string, author_id: string, slug: string, title: string|null, latest_status: string|null, published: int|string, es_published: int|string|null, gl_published: int|string|null, es_slug: string|null, gl_slug: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT
                editorial.id,
                editorial.author_id,
                editorial.slug,
                latest.title,
                latest.status AS latest_status,
                CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM recipe_version published_version
                        WHERE published_version.recipe_id = editorial.id
                          AND published_version.status = :published_status
                    ) THEN 1
                    ELSE 0
                END AS published,
                COALESCE(tr.es_published, 0) AS es_published,
                COALESCE(tr.gl_published, 0) AS gl_published,
                public_localizations.es_slug,
                public_localizations.gl_slug
            FROM recipe editorial
            LEFT JOIN LATERAL (
                SELECT rv.id, rv.title, rv.status
                FROM recipe_version rv
                WHERE rv.recipe_id = editorial.id
                ORDER BY rv.version_number DESC
                LIMIT 1
            ) latest ON TRUE
            LEFT JOIN LATERAL (
                SELECT
                    MAX(CASE WHEN rl.locale = 'es' AND rl.is_published THEN 1 ELSE 0 END) AS es_published,
                    MAX(CASE WHEN rl.locale = 'gl' AND rl.is_published THEN 1 ELSE 0 END) AS gl_published
                FROM recipe_localization rl
                WHERE rl.recipe_id = editorial.id
                  AND rl.version_id = latest.id
            ) tr ON TRUE
            LEFT JOIN LATERAL (
                SELECT MAX(CASE WHEN l.locale = 'es' THEN l.slug END) AS es_slug,
                       MAX(CASE WHEN l.locale = 'gl' THEN l.slug END) AS gl_slug
                {$publicFrom}
                WHERE r.id = editorial.id AND {$publicVisible}
            ) public_localizations ON TRUE
            {$authorFilter}
            ORDER BY editorial.id ASC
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
                public_slugs: [
                    'es' => null === $row['es_slug'] ? null : (string) $row['es_slug'],
                    'gl' => null === $row['gl_slug'] ? null : (string) $row['gl_slug'],
                ],
            ),
            $rows,
        );
    }
}
