<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use InvalidArgumentException;

final readonly class RecipeStep
{
    public function __construct(
        private int $position,
        private string $instruction,
        private ?int $durationSeconds = null,
        private ?int $temperatureCelsius = null,
    ) {
        if ($position < 1) {
            throw new InvalidArgumentException('Step position must be positive.');
        }

        if ('' === trim($instruction)) {
            throw new InvalidArgumentException('Step instruction cannot be empty.');
        }

        if (null !== $durationSeconds && $durationSeconds < 0) {
            throw new InvalidArgumentException('Step duration cannot be negative.');
        }
    }

    public function position(): int

    {

        return $this->position;

    }
    public function instruction(): string
    {
        return $this->instruction;
    }
    public function durationSeconds(): ?int
    {
        return $this->durationSeconds;
    }
    public function temperatureCelsius(): ?int
    {
        return $this->temperatureCelsius;
    }
}
