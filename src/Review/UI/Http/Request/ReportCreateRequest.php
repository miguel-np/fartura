<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use App\Review\Domain\ModerationPolicy;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReportCreateRequest
{
    public function __construct(
        #[Assert\Choice(choices: ModerationPolicy::REPORT_TARGET_TYPES)]
        public string $targetType = '',
        #[Assert\Uuid]
        public string $targetId = '',
        #[Assert\Choice(choices: ModerationPolicy::REPORT_REASONS)]
        public string $reason = '',
    ) {}
}
