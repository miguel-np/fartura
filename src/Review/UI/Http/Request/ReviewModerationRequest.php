<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use App\Review\Domain\ModerationPolicy;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReviewModerationRequest
{
    public function __construct(
        #[Assert\Choice(choices: ModerationPolicy::REVIEW_DECISIONS)]
        public string $status = '',
    ) {}
}
