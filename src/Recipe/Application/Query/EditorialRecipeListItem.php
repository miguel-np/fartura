<?php

declare(strict_types=1);

namespace App\Recipe\Application\Query;

final readonly class EditorialRecipeListItem
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $title,
        public ?string $latestStatus,
        public bool $published,
        public bool $publishable,
    ) {}
}
