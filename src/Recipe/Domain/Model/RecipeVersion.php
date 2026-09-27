<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use InvalidArgumentException;

final class RecipeVersion
{
    /** @var list<RecipeIngredient> */
    private array $ingredients = [];

    /** @var list<RecipeStep> */
    private array $steps = [];

    private function __construct(
        private readonly int $versionNumber,
        private string $title,
        private ?string $description,
        private RecipeStatus $status,
        private readonly ?int $prepMinutes,
        private readonly ?int $cookMinutes,
        private readonly ?int $servings,
        private readonly ?string $difficulty,
    ) {
        if ($versionNumber < 1) {
            throw new InvalidArgumentException('Version number must be positive.');
        }

        if ('' === trim($title)) {
            throw new InvalidArgumentException('Recipe title cannot be empty.');
        }

        if (null !== $prepMinutes && $prepMinutes < 0) {
            throw new InvalidArgumentException('Preparation time cannot be negative.');
        }

        if (null !== $cookMinutes && $cookMinutes < 0) {
            throw new InvalidArgumentException('Cooking time cannot be negative.');
        }

        if (null !== $servings && $servings < 1) {
            throw new InvalidArgumentException('Servings must be positive.');
        }
    }

    public static function draft(
        int $versionNumber,
        string $title,
        ?string $description = null,
        ?int $prepMinutes = null,
        ?int $cookMinutes = null,
        ?int $servings = null,
        ?string $difficulty = null,
    ): self {
        return new self(
            $versionNumber,
            $title,
            $description,
            RecipeStatus::Draft,
            $prepMinutes,
            $cookMinutes,
            $servings,
            $difficulty,
        );
    }

    /**
     * @param list<RecipeIngredient> $ingredients
     * @param list<RecipeStep> $steps
     */
    public static function reconstitute(
        int $versionNumber,
        string $title,
        ?string $description,
        RecipeStatus $status,
        ?int $prepMinutes,
        ?int $cookMinutes,
        ?int $servings,
        ?string $difficulty,
        array $ingredients,
        array $steps,
    ): self {
        $version = new self(
            $versionNumber,
            $title,
            $description,
            $status,
            $prepMinutes,
            $cookMinutes,
            $servings,
            $difficulty,
        );

        foreach ($ingredients as $ingredient) {
            $version->addIngredient($ingredient);
        }

        foreach ($steps as $step) {
            $version->addStep($step);
        }

        return $version;
    }

    public function addIngredient(RecipeIngredient $ingredient): void
    {
        $this->ensureUniquePosition($ingredient->position(), array_map(
            static fn(RecipeIngredient $item): int => $item->position(),
            $this->ingredients,
        ));

        $this->ingredients[] = $ingredient;
        usort($this->ingredients, static fn(RecipeIngredient $a, RecipeIngredient $b): int => $a->position() <=> $b->position());
    }

    public function addStep(RecipeStep $step): void
    {
        $this->ensureUniquePosition($step->position(), array_map(
            static fn(RecipeStep $item): int => $item->position(),
            $this->steps,
        ));

        $this->steps[] = $step;
        usort($this->steps, static fn(RecipeStep $a, RecipeStep $b): int => $a->position() <=> $b->position());
    }

    public function publish(): void
    {
        if ([] === $this->ingredients || [] === $this->steps) {
            throw new InvalidArgumentException('A recipe version needs ingredients and steps before publication.');
        }

        $this->status = RecipeStatus::Published;
    }

    public function archive(): void
    {
        $this->status = RecipeStatus::Archived;
    }

    public function versionNumber(): int

    {

        return $this->versionNumber;

    }
    public function title(): string
    {
        return $this->title;
    }
    public function description(): ?string
    {
        return $this->description;
    }
    public function status(): RecipeStatus
    {
        return $this->status;
    }
    public function prepMinutes(): ?int
    {
        return $this->prepMinutes;
    }
    public function cookMinutes(): ?int
    {
        return $this->cookMinutes;
    }
    public function servings(): ?int
    {
        return $this->servings;
    }
    public function difficulty(): ?string
    {
        return $this->difficulty;
    }

    /** @return list<RecipeIngredient> */
    public function ingredients(): array
    {
        return $this->ingredients;
    }

    /** @return list<RecipeStep> */
    public function steps(): array
    {
        return $this->steps;
    }

    /** @param list<int> $positions */
    private function ensureUniquePosition(int $position, array $positions): void
    {
        if (in_array($position, $positions, true)) {
            throw new InvalidArgumentException('Positions inside a recipe version must be unique.');
        }
    }
}
