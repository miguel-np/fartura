<?php

declare(strict_types=1);

namespace App\Review\Domain;

use InvalidArgumentException;

final class ModerationPolicy
{
    public const array REPORT_REASONS = ['spam', 'abuse', 'offensive', 'impersonation', 'illegal', 'advertising', 'other'];
    public const array REPORT_TARGET_TYPES = ['recipe', 'review', 'user', 'media'];
    public const array REPORT_DECISIONS = ['reviewing', 'resolved', 'rejected'];
    public const array REVIEW_DECISIONS = ['approved', 'rejected'];

    public static function shouldHideAfterDecision(string $status, bool $otherResolved): bool
    {
        if (!in_array($status, ['resolved', 'rejected'], true)) {
            throw new InvalidArgumentException('Report decision must be final.');
        }

        return 'resolved' === $status || $otherResolved;
    }
}
