<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use DateTimeImmutable;
use InvalidArgumentException;

final class RecipeLocalization
{
    /**
     * @param list<array{position:int,reference:string,preparation:?string}> $ingredientText
     * @param list<array{position:int,instruction:string}> $stepText
     */
    public function __construct(
        private readonly RecipeId $recipeId,
        private readonly int $versionNumber,
        private readonly string $locale,
        private readonly Slug $slug,
        private readonly string $title,
        private readonly ?string $description,
        private readonly array $ingredientText,
        private readonly array $stepText,
        private bool $published = false,
        private ?DateTimeImmutable $publishedAt = null,
        private ?DateTimeImmutable $modifiedAt = null,
    ) {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        if ($versionNumber < 1 || '' === trim($title)) {
            throw new InvalidArgumentException('Recipe translation metadata is invalid.');
        }

        $ingredientPositions = [];
        foreach ($ingredientText as $ingredient) {
            if ($ingredient['position'] < 1 || '' === trim($ingredient['reference']) || in_array($ingredient['position'], $ingredientPositions, true)) {
                throw new InvalidArgumentException('Recipe ingredient translation is invalid.');
            }
            $ingredientPositions[] = $ingredient['position'];
        }

        $stepPositions = [];
        foreach ($stepText as $step) {
            if ($step['position'] < 1 || '' === trim($step['instruction']) || in_array($step['position'], $stepPositions, true)) {
                throw new InvalidArgumentException('Recipe step translation is invalid.');
            }
            $stepPositions[] = $step['position'];
        }
    }

    public static function fromSpanishVersion(Recipe $recipe, RecipeVersion $version): self
    {
        $ingredients = array_map(
            static fn(RecipeIngredient $ingredient): array => [
                'position' => $ingredient->position(),
                'reference' => $ingredient->ingredientReference(),
                'preparation' => $ingredient->preparation(),
            ],
            $version->ingredients(),
        );
        $steps = array_map(
            static fn(RecipeStep $step): array => [
                'position' => $step->position(),
                'instruction' => $step->instruction(),
            ],
            $version->steps(),
        );

        return new self(
            $recipe->id(),
            $version->versionNumber(),
            'es',
            $recipe->slug(),
            $version->title(),
            $version->description(),
            $ingredients,
            $steps,
            RecipeStatus::Published === $version->status(),
        );
    }

    public function markPublished(DateTimeImmutable $publishedAt): void
    {
        $this->published = true;
        $this->publishedAt ??= $publishedAt;
        $this->modifiedAt = $publishedAt;
    }

    public function recipeId(): RecipeId
    {
        return $this->recipeId;
    }

    public function versionNumber(): int
    {
        return $this->versionNumber;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function slug(): Slug
    {
        return $this->slug;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /** @return list<array{position:int,reference:string,preparation:?string}> */
    public function ingredientText(): array
    {
        return $this->ingredientText;
    }

    /** @return list<array{position:int,instruction:string}> */
    public function stepText(): array
    {
        return $this->stepText;
    }

    public function isPublished(): bool
    {
        return $this->published;
    }

    public function publishedAt(): ?DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function modifiedAt(): ?DateTimeImmutable
    {
        return $this->modifiedAt;
    }
}
