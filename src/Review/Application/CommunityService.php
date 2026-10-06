<?php

declare(strict_types=1);

namespace App\Review\Application;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class CommunityService
{
    public const array REPORT_REASONS = [
        'spam',
        'abuse',
        'offensive',
        'impersonation',
        'illegal',
        'advertising',
        'other',
    ];

    public const array REPORTABLE_TARGET_TYPES = [
        'recipe',
        'review',
        'user',
        'media',
    ];

    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function toggleFavorite(string $userEmail, string $recipeId): bool
    {
        $userId = $this->userId($userEmail);
        $inserted = $this->connection->executeStatement(
            'INSERT INTO recipe_favorite (user_id, recipe_id, created_at)
             VALUES (:user, :recipe, CURRENT_TIMESTAMP)
             ON CONFLICT (user_id, recipe_id) DO NOTHING',
            ['user' => $userId, 'recipe' => $recipeId],
        );

        if (1 === $inserted) {
            return true;
        }

        $this->connection->delete('recipe_favorite', [
            'user_id' => $userId,
            'recipe_id' => $recipeId,
        ]);

        return false;
    }

    public function createCollection(string $userEmail, string $name): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_collection', [
            'id' => $id,
            'user_id' => $this->userId($userEmail),
            'name' => trim($name),
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function addReview(string $userEmail, string $recipeId, int $rating, ?string $body): string
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_review', [
            'id' => $id,
            'user_id' => $this->userId($userEmail),
            'recipe_id' => $recipeId,
            'rating' => $rating,
            'body' => null === $body ? null : trim($body),
            'status' => 'pending',
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * @return list<array{id: string, rating: int, body: ?string, status: string, created_at: string}>
     */
    public function myReviewsForRecipe(string $userEmail, string $recipeId): array
    {
        /** @var list<array{id: string, rating: int, body: ?string, status: string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT rv.id, rv.rating, rv.body, rv.status, rv.created_at
             FROM recipe_review rv
             WHERE rv.user_id = :user AND rv.recipe_id = :recipe
             ORDER BY rv.created_at DESC',
            ['user' => $this->userId($userEmail), 'recipe' => $recipeId],
        );
    }

    public function updateReview(string $userEmail, string $reviewId, string $recipeId, int $rating, ?string $body): void
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $updated = $this->connection->executeStatement(
            "UPDATE recipe_review
             SET rating = :rating, body = :body, status = 'pending'
             WHERE id = :id AND recipe_id = :recipe AND user_id = :user",
            [
                'rating' => $rating,
                'body' => null === $body ? null : trim($body),
                'id' => $reviewId,
                'recipe' => $recipeId,
                'user' => $this->userId($userEmail),
            ],
        );

        if (1 !== $updated) {
            throw new InvalidArgumentException('Review not found or not owned by the current user.');
        }
    }

    public function deleteReview(string $userEmail, string $reviewId, string $recipeId): void
    {
        $deleted = $this->connection->executeStatement(
            'DELETE FROM recipe_review WHERE id = :id AND recipe_id = :recipe AND user_id = :user',
            [
                'id' => $reviewId,
                'recipe' => $recipeId,
                'user' => $this->userId($userEmail),
            ],
        );

        if (1 !== $deleted) {
            throw new InvalidArgumentException('Review not found or not owned by the current user.');
        }
    }

    public function moderateReview(string $reviewId, string $status): void
    {
        if (!in_array($status, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Unsupported moderation status.');
        }

        $this->connection->update('recipe_review', ['status' => $status], ['id' => $reviewId]);
    }

    /**
     * @return array{created: bool, id: string}
     */
    public function createReport(string $userEmail, string $targetType, string $targetId, string $reason): array
    {
        if (!in_array($targetType, self::REPORTABLE_TARGET_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported report target type.');
        }
        if (!Uuid::isValid($targetId)) {
            throw new InvalidArgumentException('Report target id must be a valid UUID.');
        }
        if (!in_array($reason, self::REPORT_REASONS, true)) {
            throw new InvalidArgumentException('Unsupported report reason.');
        }

        $userId = $this->userId($userEmail);
        $id = Uuid::v7()->toRfc4122();
        $created = 1 === $this->connection->executeStatement(
            "INSERT INTO content_report (
                id, reporter_id, target_type, target_id, reason, status, created_at
             ) VALUES (
                :id, :reporter_id, :target_type, :target_id, :reason, 'reported', CURRENT_TIMESTAMP
             )
             ON CONFLICT (reporter_id, target_type, target_id) DO NOTHING",
            [
                'id' => $id,
                'reporter_id' => $userId,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'reason' => $reason,
            ],
        );

        if (!$created) {
            $existingId = $this->connection->fetchOne(
                'SELECT id FROM content_report
                 WHERE reporter_id = :reporter_id AND target_type = :target_type AND target_id = :target_id',
                [
                    'reporter_id' => $userId,
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                ],
            );

            return ['created' => false, 'id' => is_string($existingId) ? $existingId : $id];
        }

        return ['created' => true, 'id' => $id];
    }

    /** @return list<array{id: string, target_type: string, target_id: string, reason: string, status: string, reporter_email: string, created_at: string, resolved_by: ?string, resolved_at: ?string}> */
    public function reports(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));

        /** @var list<array{id: string, target_type: string, target_id: string, reason: string, status: string, reporter_email: string, created_at: string, resolved_by: ?string, resolved_at: ?string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT
                cr.id,
                cr.target_type,
                cr.target_id,
                cr.reason,
                cr.status,
                reporter.email AS reporter_email,
                cr.created_at,
                resolver.email AS resolved_by,
                cr.resolved_at
             FROM content_report cr
             INNER JOIN app_user reporter ON reporter.id = cr.reporter_id
             LEFT JOIN app_user resolver ON resolver.id = cr.resolved_by
             ORDER BY CASE cr.status WHEN \'reported\' THEN 0 WHEN \'reviewing\' THEN 1 ELSE 2 END, cr.created_at ASC
             LIMIT ' . $limit,
        );
    }

    public function resolveReport(string $adminEmail, string $reportId, string $status): void
    {
        if (!in_array($status, ['reviewing', 'resolved', 'rejected'], true)) {
            throw new InvalidArgumentException('Unsupported report status.');
        }
        if (!Uuid::isValid($reportId)) {
            throw new InvalidArgumentException('Report id must be a valid UUID.');
        }

        $adminId = $this->userId($adminEmail);
        $this->connection->beginTransaction();

        try {
            $report = $this->connection->fetchAssociative(
                'SELECT target_type, target_id, reason
                 FROM content_report
                 WHERE id = :id
                 FOR UPDATE',
                ['id' => $reportId],
            );

            if (false === $report) {
                throw new InvalidArgumentException('Report not found.');
            }

            if ('reviewing' === $status) {
                $this->connection->update(
                    'content_report',
                    [
                        'status' => 'reviewing',
                        'resolved_by' => $adminId,
                        'resolution_note' => 'Report is being reviewed.',
                        'resolved_at' => null,
                    ],
                    ['id' => $reportId],
                );
            } else {
                $resolvedReports = (int) $this->connection->fetchOne(
                    "SELECT COUNT(*)
                     FROM content_report
                     WHERE target_type = :target_type
                       AND target_id = :target_id
                       AND status = 'resolved'
                       AND id <> :report_id",
                    [
                        'target_type' => $report['target_type'],
                        'target_id' => $report['target_id'],
                        'report_id' => $reportId,
                    ],
                );
                $visibility = 'resolved' === $status || $resolvedReports > 0 ? 'hidden' : 'visible';
                $this->connection->executeStatement(
                    "INSERT INTO content_moderation (
                        target_type, target_id, visibility, reason, moderated_by, updated_at
                     ) VALUES (
                        :target_type, :target_id, :visibility, :reason, :moderated_by, CURRENT_TIMESTAMP
                     )
                     ON CONFLICT (target_type, target_id) DO UPDATE SET
                        visibility = EXCLUDED.visibility,
                        reason = EXCLUDED.reason,
                        moderated_by = EXCLUDED.moderated_by,
                        updated_at = EXCLUDED.updated_at",
                    [
                        'target_type' => $report['target_type'],
                        'target_id' => $report['target_id'],
                        'visibility' => $visibility,
                        'reason' => $report['reason'],
                        'moderated_by' => $adminId,
                    ],
                );
                $this->connection->update(
                    'content_report',
                    [
                        'status' => $status,
                        'resolved_by' => $adminId,
                        'resolution_note' => 'resolved' === $status
                            ? 'Global moderation hid the reported content.'
                            : 'Report rejected; content remains publicly visible.',
                        'resolved_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    ],
                    ['id' => $reportId],
                );
            }

            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }
    }

    public function isPubliclyVisible(string $targetType, string $targetId): bool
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

    public function isFavorite(string $userEmail, string $recipeId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $this->userId($userEmail), 'recipe' => $recipeId],
        );
    }

    /** @return list<array{recipe_id: string, slug: string, title: string}> */
    public function listFavoriteRecipes(string $userEmail): array
    {
        /** @var list<array{recipe_id: string, slug: string, title: string}> */
        return $this->connection->fetchAllAssociative(
            "SELECT f.recipe_id, r.slug, v.title
             FROM recipe_favorite f
             INNER JOIN recipe r ON r.id = f.recipe_id
             INNER JOIN recipe_version v ON v.recipe_id = r.id AND v.status = 'published'
             WHERE f.user_id = :user
             ORDER BY f.created_at DESC",
            ['user' => $this->userId($userEmail)],
        );
    }

    /** @return list<array{id: string, name: string, created_at: string}> */
    public function listCollections(string $userEmail): array
    {
        /** @var list<array{id: string, name: string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT id, name, created_at
             FROM recipe_collection
             WHERE user_id = :user
             ORDER BY created_at DESC',
            ['user' => $this->userId($userEmail)],
        );
    }

    /** @return list<array{id: string, rating: int, body: ?string, created_at: string}> */
    public function approvedReviewsForRecipe(string $recipeId): array
    {
        /** @var list<array{id: string, rating: int, body: ?string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            "SELECT id, rating, body, created_at
             FROM recipe_review
             WHERE recipe_id = :recipe
               AND status = 'approved'
               AND NOT EXISTS (
                   SELECT 1
                   FROM content_moderation cm
                   WHERE cm.target_type = 'review'
                     AND cm.target_id = recipe_review.id
                     AND cm.visibility = 'hidden'
               )
             ORDER BY created_at DESC
             LIMIT 50",
            ['recipe' => $recipeId],
        );
    }

    /** @return list<array{id: string, rating: int, body: ?string, created_at: string, author_email: string, slug: ?string, title: ?string}> */
    public function pendingReviews(): array
    {
        /** @var list<array{id: string, rating: int, body: ?string, created_at: string, author_email: string, slug: ?string, title: ?string}> */
        return $this->connection->fetchAllAssociative(
            "SELECT rv.id, rv.rating, rv.body, rv.created_at, u.email AS author_email, r.slug, v.title
             FROM recipe_review rv
             INNER JOIN app_user u ON u.id = rv.user_id
             LEFT JOIN recipe r ON r.id = rv.recipe_id
             LEFT JOIN recipe_version v ON v.recipe_id = r.id AND v.status = 'published'
             WHERE rv.status = 'pending'
             ORDER BY rv.created_at ASC
             LIMIT 100",
        );
    }

    private function userId(string $email): string
    {
        $id = $this->connection->fetchOne('SELECT id FROM app_user WHERE email = :email', ['email' => $email]);
        if (!is_string($id) || '' === $id) {
            throw new RuntimeException('Authenticated user record was not found.');
        }

        return $id;
    }
}
