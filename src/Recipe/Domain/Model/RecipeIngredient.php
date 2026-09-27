<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use InvalidArgumentException;

final readonly class RecipeIngredient
{
    public function __construct(
        private string $ingredientReference,
        private ?string $quantity,
        private string $unit,
        private ?string $preparation,
        private int $position,
        private bool $optional,
    ) {
        if ('' === trim($ingredientReference)) {
            throw new InvalidArgumentException('Ingredient reference cannot be empty.');
        }

        if (null !== $quantity && (float) $quantity < 0) {
            throw new InvalidArgumentException('Ingredient quantity cannot be negative.');
        }

        if ($position < 1) {
            throw new InvalidArgumentException('Ingredient position must be positive.');
        }

        if ('' === trim($unit)) {
            throw new InvalidArgumentException('Ingredient unit cannot be empty.');
        }
    }

    public function ingredientReference(): string { return $this->ingredientReference; }
    public function quantity(): ?string { return $this->quantity; }
    public function unit(): string { return $this->unit; }
    public function preparation(): ?string { return $this->preparation; }
    public function position(): int { return $this->position; }
    public function optional(): bool { return $this->optional; }
}
