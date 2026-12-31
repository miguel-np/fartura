<?php

declare(strict_types=1);

namespace App\Recipe\Application\ReadModel;

use App\Recipe\Domain\Model\RecipeStatus;

/**
 * Lightweight data contract for editorial recipe list rendering.
 */
final readonly class EditorialRecipeListItem
{
    /**
     * @param array<string, bool> $translations
     * @param array{es: ?string, gl: ?string} $public_slugs
     */
    public function __construct(
        public string $id,
        public string $author_id,
        public string $slug,
        public string $title,
        public ?RecipeStatus $latest_status,
        public bool $published,
        public bool $publishable,
        public array $translations,
        public array $public_slugs,
    ) {}
}
