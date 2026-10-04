<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use DateTimeImmutable;

final readonly class RecipeSitemapEntry
{
    public function __construct(
        public string $recipeId,
        public int $versionNumber,
        public string $locale,
        public string $slug,
        public ?DateTimeImmutable $modifiedAt,
    ) {}
}
