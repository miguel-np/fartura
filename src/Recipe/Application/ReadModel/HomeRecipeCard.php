<?php

declare(strict_types=1);

namespace App\Recipe\Application\ReadModel;

final readonly class HomeRecipeCard
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $title,
        public string $contentLocale,
        public ?string $description,
        public ?int $prepMinutes,
        public ?int $cookMinutes,
        public ?int $servings,
        public ?string $difficulty,
        public ?float $averageRating,
        public int $ratingCount,
        public ?string $coverMediaId = null,
    ) {}

    public function getTotalMinutes(): ?int
    {
        if (null === $this->prepMinutes && null === $this->cookMinutes) {
            return null;
        }

        return ($this->prepMinutes ?? 0) + ($this->cookMinutes ?? 0);
    }
}
