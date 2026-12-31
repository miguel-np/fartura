<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Query\ModerationReadRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use UnexpectedValueException;

final readonly class DoctrineModerationReadRepository implements ModerationReadRepository
{
    public function __construct(private Connection $connection) {}

    public function moderationOverview(): array
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM recipe_review WHERE status = 'pending') AS pending_reviews_count,
                (SELECT COUNT(*) FROM content_report WHERE status IN ('reported', 'reviewing')) AS open_reports_count
            SQL);
        if (false === $row) {
            throw new UnexpectedValueException('Moderation counts could not be read.');
        }

        return [
            'pending_reviews_count' => ReadRow::integer($row, 'pending_reviews_count', 0),
            'open_reports_count' => ReadRow::integer($row, 'open_reports_count', 0),
        ];
    }

    public function totalReports(): int
    {
        $row = $this->connection->fetchAssociative('SELECT COUNT(*) AS count FROM content_report');
        if (false === $row) {
            throw new UnexpectedValueException('Report count could not be read.');
        }

        return ReadRow::integer($row, 'count', 0);
    }

    public function pendingReviews(string $query = '', ?int $rating = null, int $limit = 100): array
    {
        $conditions = ["rv.status = 'pending'"];
        $params = ['limit' => max(1, min($limit, 500))];
        $types = ['limit' => ParameterType::INTEGER];
        if (null !== $rating) {
            $conditions[] = 'rv.rating = :rating';
            $params['rating'] = $rating;
            $types['rating'] = ParameterType::INTEGER;
        }
        if ('' !== $query) {
            $conditions[] = "POSITION(LOWER(:query) IN LOWER(CONCAT_WS(' ', COALESCE(v.title, ''), COALESCE(r.slug, ''), u.email, COALESCE(rv.body, ''), loc.title, loc.slug))) > 0";
            $params['query'] = $query;
            $types['query'] = ParameterType::STRING;
        }
        $sql = 'SELECT rv.id, rv.rating, rv.body, rv.created_at, u.email AS author_email,
                    loc.slug, loc.locale AS content_locale, COALESCE(loc.title, v.title, r.slug) AS title
             FROM recipe_review rv
             INNER JOIN app_user u ON u.id = rv.user_id
             LEFT JOIN recipe r ON r.id = rv.recipe_id
             LEFT JOIN recipe_version v ON v.recipe_id = r.id AND v.status = \'published\'
             LEFT JOIN LATERAL (
                 SELECT l.title, l.slug, l.locale ' . PublicRecipeReadRelation::FROM . '
                 WHERE r.id = rv.recipe_id AND ' . PublicRecipeReadRelation::VISIBLE . '
                 ORDER BY l.locale LIMIT 1
             ) loc ON TRUE
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY rv.created_at ASC, rv.id ASC LIMIT :limit';

        return array_map(static fn(array $row): array => [
            'id' => ReadRow::string($row, 'id'),
            'rating' => ReadRow::nullableInteger($row, 'rating', 1),
            'body' => ReadRow::nullableString($row, 'body'),
            'created_at' => ReadRow::string($row, 'created_at'),
            'author_email' => ReadRow::string($row, 'author_email'),
            'slug' => ReadRow::nullableString($row, 'slug'),
            'content_locale' => ReadRow::nullableString($row, 'content_locale'),
            'title' => ReadRow::nullableString($row, 'title'),
        ], $this->connection->fetchAllAssociative($sql, $params, $types));
    }

    public function reports(string $query = '', ?string $status = null, int $limit = 100): array
    {
        $conditions = [];
        $params = ['limit' => max(1, min($limit, 500))];
        $types = ['limit' => ParameterType::INTEGER];
        if (null !== $status) {
            $conditions[] = 'cr.status = :status';
            $params['status'] = $status;
            $types['status'] = ParameterType::STRING;
        }
        if ('' !== $query) {
            $conditions[] = "POSITION(LOWER(:query) IN LOWER(CONCAT_WS(' ', cr.target_type, cr.target_id::text, cr.reason, reporter.email, loc.title, rv.body, account.public_display_name))) > 0";
            $params['query'] = $query;
            $types['query'] = ParameterType::STRING;
        }
        $sql = 'SELECT cr.id, cr.target_type, cr.target_id, cr.reason, cr.status,
                       reporter.email AS reporter_email, cr.created_at,
                       COALESCE(loc.title, account.public_display_name, media.mime_type) AS target_title,
                       loc.slug AS target_slug, loc.locale AS target_locale, rv.body AS review_body,
                       resolver.email AS resolved_by, cr.resolved_at,
                       COALESCE(cm.visibility, \'visible\') AS moderation_visibility
                FROM content_report cr
                INNER JOIN app_user reporter ON reporter.id = cr.reporter_id
                LEFT JOIN app_user resolver ON resolver.id = cr.resolved_by
                LEFT JOIN content_moderation cm ON cm.target_type = cr.target_type AND cm.target_id = cr.target_id
                LEFT JOIN app_user account ON cr.target_type = \'user\' AND account.id = cr.target_id
                LEFT JOIN media_asset media ON cr.target_type = \'media\' AND media.id = cr.target_id
                LEFT JOIN recipe_review rv ON cr.target_type = \'review\' AND rv.id = cr.target_id
                LEFT JOIN LATERAL (
                    SELECT l.title, l.slug, l.locale ' . PublicRecipeReadRelation::FROM . '
                    WHERE r.id = CASE WHEN cr.target_type = \'recipe\' THEN cr.target_id ELSE rv.recipe_id END
                      AND ' . PublicRecipeReadRelation::VISIBLE . '
                    ORDER BY l.locale LIMIT 1
                ) loc ON TRUE'
                . ([] === $conditions ? '' : ' WHERE ' . implode(' AND ', $conditions))
                . " ORDER BY CASE cr.status WHEN 'reported' THEN 0 WHEN 'reviewing' THEN 1 ELSE 2 END,
                            cr.created_at ASC, cr.id ASC LIMIT :limit";

        return array_map(static fn(array $row): array => [
            'id' => ReadRow::string($row, 'id'),
            'target_type' => ReadRow::string($row, 'target_type'),
            'target_id' => ReadRow::string($row, 'target_id'),
            'target_title' => ReadRow::nullableString($row, 'target_title'),
            'target_slug' => ReadRow::nullableString($row, 'target_slug'),
            'target_locale' => ReadRow::nullableString($row, 'target_locale'),
            'review_body' => ReadRow::nullableString($row, 'review_body'),
            'reason' => ReadRow::string($row, 'reason'),
            'status' => ReadRow::string($row, 'status'),
            'reporter_email' => ReadRow::string($row, 'reporter_email'),
            'created_at' => ReadRow::string($row, 'created_at'),
            'resolved_by' => ReadRow::nullableString($row, 'resolved_by'),
            'resolved_at' => ReadRow::nullableString($row, 'resolved_at'),
            'moderation_visibility' => ReadRow::string($row, 'moderation_visibility'),
        ], $this->connection->fetchAllAssociative($sql, $params, $types));
    }
}
