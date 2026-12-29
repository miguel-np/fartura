<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use App\Review\Domain\ModerationPolicy;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReportResolveRequest
{
    public function __construct(
        #[Assert\Choice(choices: ModerationPolicy::REPORT_DECISIONS)]
        public string $status = '',
    ) {}
}
