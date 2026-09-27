<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use InvalidArgumentException;

final readonly class RecipeId
{
    private function __construct(
        private string $value,
    ) {
    }

    public static function fromString(string $value): self
    {
        $value = trim($value);

        if ('' === $value) {
            throw new InvalidArgumentException('Recipe id cannot be empty.');
        }

        return new self($value);
    }

    public function value(): string
    {
        return $this->value;
    }
}
