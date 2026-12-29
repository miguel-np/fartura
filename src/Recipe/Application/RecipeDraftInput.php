<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use InvalidArgumentException;

final readonly class RecipeDraftInput
{
    /**
     * @param list<array{reference: string, quantity: ?string, unit: string, preparation: ?string, optional: bool}> $ingredients
     * @param list<array{instruction: string, durationSeconds: ?int, temperatureCelsius: ?int}> $steps
     */
    private function __construct(
        public string $title,
        public ?string $description,
        public ?int $prepMinutes,
        public ?int $cookMinutes,
        public ?int $servings,
        public ?string $difficulty,
        public array $ingredients,
        public array $steps,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $ingredients = [];
        foreach (self::rows($payload, 'ingredients') as $row) {
            $quantity = $row['quantity'] ?? null;
            if (is_int($quantity) || (is_float($quantity) && is_finite($quantity))) {
                $quantity = (string) $quantity;
            }
            if (null !== $quantity && !is_string($quantity)) {
                throw new InvalidArgumentException('Ingredient quantity must be numeric.');
            }
            $optional = $row['optional'] ?? false;
            if (!is_bool($optional)) {
                throw new InvalidArgumentException('Ingredient optional flag must be boolean.');
            }
            $ingredients[] = [
                'reference' => self::text($row, 'reference', 180) ?? '',
                'quantity' => '' === $quantity ? null : $quantity,
                'unit' => self::text($row, 'unit', 40) ?? 'unidad',
                'preparation' => self::text($row, 'preparation', 180),
                'optional' => $optional,
            ];
        }

        $steps = [];
        foreach (self::rows($payload, 'steps') as $row) {
            $steps[] = [
                'instruction' => self::text($row, 'instruction', 5000) ?? '',
                'durationSeconds' => self::integer($row, 'durationSeconds', 0),
                'temperatureCelsius' => self::integer($row, 'temperatureCelsius', -100, 400),
            ];
        }

        return new self(
            trim(self::text($payload, 'title', 180) ?? ''),
            self::text($payload, 'description', 5000),
            self::integer($payload, 'prepMinutes', 0),
            self::integer($payload, 'cookMinutes', 0),
            self::integer($payload, 'servings', 1),
            self::text($payload, 'difficulty', 30),
            $ingredients,
            $steps,
        );
    }

    /** @param array<string, mixed> $payload */
    private static function text(array $payload, string $key, int $maxLength): ?string
    {
        $value = $payload[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException(sprintf('Invalid text field "%s".', $key));
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function integer(array $payload, string $key, int $minimum, int $maximum = 2147483647): ?int
    {
        $value = $payload[$key] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException(sprintf('Invalid numeric field "%s".', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private static function rows(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
            throw new InvalidArgumentException(sprintf('Invalid list "%s".', $key));
        }
        $rows = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException(sprintf('Invalid entry in "%s".', $key));
            }
            $fields = [];
            foreach ($row as $name => $entry) {
                if (!is_string($name)) {
                    throw new InvalidArgumentException(sprintf('Invalid field in "%s".', $key));
                }
                $fields[$name] = $entry;
            }
            $rows[] = $fields;
        }

        return $rows;
    }
}
