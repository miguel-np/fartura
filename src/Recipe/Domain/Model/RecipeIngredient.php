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

        if (null !== $quantity && !self::isValidQuantity($quantity)) {
            throw new InvalidArgumentException('Ingredient quantity must be a non-negative decimal with up to 3 decimals.');
        }

        if ('' === trim($unit)) {
            throw new InvalidArgumentException('Ingredient unit cannot be empty.');
        }

        if ($position < 1) {
            throw new InvalidArgumentException('Ingredient position must be positive.');
        }
    }

    public static function isValidQuantity(string $quantity): bool
    {
        return 1 === preg_match('/^(?:0|[1-9]\d{0,8})(?:\.\d{1,3})?$/', $quantity) && (float) $quantity >= 0;
    }

    public function ingredientReference(): string
    {
        return $this->ingredientReference;
    }
    public function quantity(): ?string
    {
        return $this->quantity;
    }
    public function unit(): string
    {
        return $this->unit;
    }
    public function preparation(): ?string
    {
        return $this->preparation;
    }
    public function position(): int
    {
        return $this->position;
    }
    public function optional(): bool
    {
        return $this->optional;
    }
}
