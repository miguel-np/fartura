<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReportCreateRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['recipe', 'review', 'user', 'media'])]
        public string $targetType = '',
        #[Assert\Uuid]
        public string $targetId = '',
        #[Assert\Choice(choices: ['spam', 'abuse', 'offensive', 'impersonation', 'illegal', 'advertising', 'other'])]
        public string $reason = '',
    ) {}
}
