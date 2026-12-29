<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\PublicAuthorRecipesQuery;
use App\Recipe\Application\ReadModel\HomeRecipeCard;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class DoctrinePublicAuthorRecipesQuery implements PublicAuthorRecipesQuery
{
    public function __construct(private Connection $connection) {}

    public function countVisiblePublished(string $authorId): int
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(DISTINCT r.id) AS count ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE . ' AND r.author_id = :author_id',
            ['author_id' => $authorId],
        );
        if (false === $row) {
            throw new UnexpectedValueException('Missing public author recipe count.');
        }

        return ReadRow::integer($row, 'count', 0);
    }

    public function findVisiblePublished(string $authorId, string $locale, int $limit, int $offset): array
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Author profile locale must be es or gl.');
        }
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new InvalidArgumentException('Author profile pagination bounds are invalid.');
        }

        $relation = PublicRecipeReadRelation::FROM;
        $visible = PublicRecipeReadRelation::VISIBLE;
        $localeRank = PublicRecipeReadRelation::PREFERRED_LOCALE_RANK;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            WITH eligible AS (
                SELECT r.id::text AS id, s.slug, l.locale AS content_locale,
                       l.title, l.description, r.cover_media_id::text AS cover_media_id,
                       v.prep_minutes, v.cook_minutes, v.servings, v.difficulty,
                       COALESCE(l.modified_at, l.published_at) AS discovery_at,
                       $localeRank
                $relation
                WHERE $visible AND r.author_id = :author_id
            )
            SELECT id, slug, content_locale, title, description, cover_media_id,
                   prep_minutes, cook_minutes, servings, difficulty
            FROM eligible
            WHERE locale_rank = 1
            ORDER BY discovery_at DESC NULLS LAST, LOWER(title) ASC, id ASC
            LIMIT :limit OFFSET :offset
            SQL,
            [
                'author_id' => $authorId,
                'locale' => $locale,
                'limit' => $limit,
                'offset' => $offset,
            ],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return array_map(
            static fn(array $row): HomeRecipeCard => new HomeRecipeCard(
                id: ReadRow::string($row, 'id'),
                slug: ReadRow::string($row, 'slug'),
                title: ReadRow::string($row, 'title'),
                contentLocale: ReadRow::string($row, 'content_locale'),
                description: ReadRow::nullableString($row, 'description'),
                prepMinutes: ReadRow::nullableInteger($row, 'prep_minutes', 0),
                cookMinutes: ReadRow::nullableInteger($row, 'cook_minutes', 0),
                servings: ReadRow::nullableInteger($row, 'servings', 0),
                difficulty: ReadRow::nullableString($row, 'difficulty'),
                averageRating: null,
                ratingCount: 0,
                coverMediaId: ReadRow::nullableString($row, 'cover_media_id'),
            ),
            $rows,
        );
    }
}
