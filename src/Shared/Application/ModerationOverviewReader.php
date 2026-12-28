<?php

declare(strict_types=1);

namespace App\Shared\Application;

interface ModerationOverviewReader
{
    /** @return array{pending_reviews_count: int, open_reports_count: int} */
    public function moderationOverview(): array;
}
