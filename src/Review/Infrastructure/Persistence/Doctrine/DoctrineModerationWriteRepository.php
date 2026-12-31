<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Port\ModerationWriteRepository;
use App\Review\Domain\ModerationPolicy;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class DoctrineModerationWriteRepository implements ModerationWriteRepository
{
    public function __construct(private Connection $connection) {}

    public function createReport(string $reportId, string $reporterId, string $targetType, string $targetId, string $reason): array
    {
        $created = 1 === $this->connection->executeStatement(
            "INSERT INTO content_report (id, reporter_id, target_type, target_id, reason, status, created_at)
             VALUES (:id, :reporter_id, :target_type, :target_id, :reason, 'reported', CURRENT_TIMESTAMP)
             ON CONFLICT (reporter_id, target_type, target_id) DO NOTHING",
            ['id' => $reportId, 'reporter_id' => $reporterId, 'target_type' => $targetType, 'target_id' => $targetId, 'reason' => $reason],
        );
        if ($created) {
            return ['created' => true, 'id' => $reportId];
        }
        $existing = $this->connection->fetchOne(
            'SELECT id FROM content_report WHERE reporter_id = :reporter_id AND target_type = :target_type AND target_id = :target_id',
            ['reporter_id' => $reporterId, 'target_type' => $targetType, 'target_id' => $targetId],
        );
        if (!is_string($existing)) {
            throw new UnexpectedValueException('The existing report is unavailable.');
        }

        return ['created' => false, 'id' => $existing];
    }

    public function resolveReport(string $moderatorId, string $reportId, string $status): void
    {
        $this->connection->transactional(function () use ($moderatorId, $reportId, $status): void {
            $report = $this->connection->fetchAssociative(
                'SELECT target_type, target_id, reason FROM content_report WHERE id = :id FOR UPDATE',
                ['id' => $reportId],
            );
            if (false === $report) {
                throw new InvalidArgumentException('Report not found.');
            }
            $targetType = ReadRow::string($report, 'target_type');
            $targetId = ReadRow::string($report, 'target_id');
            // Every decision for this target is serialized before evaluating other reports.
            $this->connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [
                'key' => 'moderation-target:' . $targetType . ':' . $targetId,
            ]);
            if ('reviewing' === $status) {
                $this->connection->update('content_report', [
                    'status' => 'reviewing', 'resolved_by' => $moderatorId,
                    'resolution_note' => 'Report is being reviewed.', 'resolved_at' => null,
                ], ['id' => $reportId]);

                return;
            }
            $otherResolved = $this->connection->fetchAssociative(
                "SELECT reason, resolved_by FROM content_report WHERE target_type = :type AND target_id = :target AND status = 'resolved' AND id <> :id ORDER BY resolved_at DESC NULLS LAST, id DESC LIMIT 1",
                ['type' => $targetType, 'target' => $targetId, 'id' => $reportId],
            );
            $hidden = ModerationPolicy::shouldHideAfterDecision($status, false !== $otherResolved);
            // A rejected report must not replace the reason or responsible moderator of an outstanding hiding decision.
            $reason = ReadRow::string($report, 'reason');
            $effectiveModerator = $moderatorId;
            if ('rejected' === $status && false !== $otherResolved) {
                $reason = ReadRow::string($otherResolved, 'reason');
                $effectiveModerator = ReadRow::nullableString($otherResolved, 'resolved_by');
            }
            $this->connection->executeStatement(
                'INSERT INTO content_moderation (target_type, target_id, visibility, reason, moderated_by, updated_at)
                 VALUES (:type, :target, :visibility, :reason, :moderator, CURRENT_TIMESTAMP)
                 ON CONFLICT (target_type, target_id) DO UPDATE SET
                    visibility = EXCLUDED.visibility, reason = EXCLUDED.reason,
                    moderated_by = EXCLUDED.moderated_by, updated_at = EXCLUDED.updated_at',
                ['type' => $targetType, 'target' => $targetId, 'visibility' => $hidden ? 'hidden' : 'visible', 'reason' => $reason, 'moderator' => $effectiveModerator],
            );
            $note = match (true) {
                'resolved' === $status => 'Global moderation hid the reported content.',
                $hidden => 'Report rejected; content remains hidden due to another resolved report.',
                default => 'Report rejected; content remains publicly visible.',
            };
            $this->connection->update('content_report', [
                'status' => $status, 'resolved_by' => $moderatorId,
                'resolution_note' => $note, 'resolved_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ], ['id' => $reportId]);
        });
    }

    public function moderateReview(string $reviewId, string $status): void
    {
        $this->connection->update('recipe_review', ['status' => $status], ['id' => $reviewId]);
    }

    public function moderatePendingReview(string $reviewId, string $status): bool
    {
        // A decision from a stale pending-queue form must not overwrite an existing decision.
        return 1 === $this->connection->update('recipe_review', ['status' => $status], ['id' => $reviewId, 'status' => 'pending']);
    }
}
