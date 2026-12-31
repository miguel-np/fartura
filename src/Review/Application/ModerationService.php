<?php

declare(strict_types=1);

namespace App\Review\Application;

use App\Review\Application\Port\ModerationWriteRepository;
use App\Review\Domain\ModerationPolicy;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

final readonly class ModerationService
{
    public function __construct(private ModerationWriteRepository $reports) {}

    /** @return array{created:bool,id:string} */
    public function createReport(string $reporterId, string $targetType, string $targetId, string $reason): array
    {
        if (!in_array($targetType, ModerationPolicy::REPORT_TARGET_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported report target type.');
        }
        if (!Uuid::isValid($targetId)) {
            throw new InvalidArgumentException('Report target id must be a valid UUID.');
        }
        if (!in_array($reason, ModerationPolicy::REPORT_REASONS, true)) {
            throw new InvalidArgumentException('Unsupported report reason.');
        }

        return $this->reports->createReport(Uuid::v7()->toRfc4122(), $reporterId, $targetType, Uuid::fromString($targetId)->toRfc4122(), $reason);
    }

    public function resolveReport(string $moderatorId, string $reportId, string $status): void
    {
        if (!in_array($status, ModerationPolicy::REPORT_DECISIONS, true)) {
            throw new InvalidArgumentException('Unsupported report status.');
        }
        if (!Uuid::isValid($reportId)) {
            throw new InvalidArgumentException('Report id must be a valid UUID.');
        }

        $this->reports->resolveReport($moderatorId, Uuid::fromString($reportId)->toRfc4122(), $status);
    }

    public function moderateReview(string $reviewId, string $status): void
    {
        $this->reports->moderateReview($this->validateReviewDecision($reviewId, $status), $status);
    }

    public function moderatePendingReview(string $reviewId, string $status): bool
    {
        return $this->reports->moderatePendingReview($this->validateReviewDecision($reviewId, $status), $status);
    }

    private function validateReviewDecision(string $reviewId, string $status): string
    {
        if (!in_array($status, ModerationPolicy::REVIEW_DECISIONS, true)) {
            throw new InvalidArgumentException('Unsupported moderation status.');
        }
        if (!Uuid::isValid($reviewId)) {
            throw new InvalidArgumentException('Review id must be a valid UUID.');
        }

        return Uuid::fromString($reviewId)->toRfc4122();
    }
}
