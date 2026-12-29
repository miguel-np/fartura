<?php

declare(strict_types=1);

namespace App\Discovery\Application\ReadModel;

final readonly class ExploreRecipeCard
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $title,
        public string $contentLocale,
        public ?string $description,
        public ?int $totalMinutes,
        public ?int $servings,
        public ?string $difficulty,
        public ?float $averageRating,
        public int $ratingCount,
        public ?string $coverMediaId,
    ) {}
}
