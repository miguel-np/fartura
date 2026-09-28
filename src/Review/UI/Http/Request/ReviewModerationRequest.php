<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReviewModerationRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['approved', 'rejected'])]
        public string $status = '',
    ) {}
}
