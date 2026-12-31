<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

interface ModerationWriteRepository
{
    /** @return array{created:bool,id:string} */
    public function createReport(string $reportId, string $reporterId, string $targetType, string $targetId, string $reason): array;

    public function resolveReport(string $moderatorId, string $reportId, string $status): void;

    public function moderateReview(string $reviewId, string $status): void;

    public function moderatePendingReview(string $reviewId, string $status): bool;
}
