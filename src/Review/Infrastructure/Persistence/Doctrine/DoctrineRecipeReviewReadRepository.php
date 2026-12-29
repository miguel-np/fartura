<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Query\RecipeReviewReadRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;

final readonly class DoctrineRecipeReviewReadRepository implements RecipeReviewReadRepository
{
    private const string VISIBLE_RECIPE = 'rv.recipe_id IN (' . PublicRecipeReadRelation::RECIPE_IDS . ')';
    private const string VISIBLE_REVIEW = <<<'SQL'
        rv.status IN ('published', 'approved')
        AND NOT EXISTS (
            SELECT 1 FROM content_moderation cm
            WHERE cm.target_type = 'review'
              AND cm.target_id = rv.id
              AND cm.visibility = 'hidden'
        )
        SQL;

    public function __construct(private Connection $connection) {}

    public function findForReviewer(string $userId, string $recipeId): array
    {
        return array_map(
            static fn(array $row): array => [
                ...self::reviewFields($row),
                'status' => ReadRow::string($row, 'status'),
            ],
            $this->connection->fetchAllAssociative(
                'SELECT rv.id, rv.rating, rv.body, rv.status, rv.created_at
                 FROM recipe_review rv
                 WHERE rv.user_id = :user AND rv.recipe_id = :recipe AND ' . self::VISIBLE_RECIPE . '
                 ORDER BY rv.created_at DESC',
                ['user' => $userId, 'recipe' => $recipeId],
            ),
        );
    }

    public function summary(string $recipeId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS count, AVG(rating) AS average
             FROM recipe_review rv
             WHERE rv.recipe_id = :recipe AND ' . self::VISIBLE_RECIPE . ' AND ' . self::VISIBLE_REVIEW,
            ['recipe' => $recipeId],
        );

        if (false === $row) {
            return ['count' => 0, 'average' => null];
        }

        $average = ReadRow::nullableFloat($row, 'average');

        return [
            'count' => ReadRow::integer($row, 'count', 0),
            'average' => null === $average ? null : round($average, 1),
        ];
    }

    public function findPublic(string $recipeId): array
    {
        return array_map(
            static fn(array $row): array => [
                ...self::reviewFields($row),
                'author_name' => ReadRow::nullableString($row, 'author_name'),
            ],
            $this->connection->fetchAllAssociative(
                'SELECT rv.id, rv.rating, rv.body, rv.created_at, u.public_display_name AS author_name
                 FROM recipe_review rv
                 INNER JOIN app_user u ON u.id = rv.user_id
                 WHERE rv.recipe_id = :recipe AND ' . self::VISIBLE_RECIPE . ' AND ' . self::VISIBLE_REVIEW . '
                 ORDER BY rv.created_at DESC LIMIT 50',
                ['recipe' => $recipeId],
            ),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, rating: int, body: ?string, created_at: string}
     */
    private static function reviewFields(array $row): array
    {
        return [
            'id' => ReadRow::string($row, 'id'),
            'rating' => ReadRow::integer($row, 'rating', 1),
            'body' => ReadRow::nullableString($row, 'body'),
            'created_at' => ReadRow::string($row, 'created_at'),
        ];
    }
}
