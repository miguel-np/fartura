<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReportResolveRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['reviewing', 'resolved', 'rejected'])]
        public string $status = '',
    ) {}
}
