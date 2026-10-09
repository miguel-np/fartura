<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReviewCreateRequest
{
    public function __construct(
        #[Assert\NotNull]
        #[Assert\Range(min: 1, max: 5)]
        public ?int $rating = null,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 5000)]
        public ?string $body = null,
    ) {}
}
