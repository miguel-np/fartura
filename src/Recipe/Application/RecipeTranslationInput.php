<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use InvalidArgumentException;

final readonly class RecipeTranslationInput
{
    /**
     * @param list<array{reference:string,preparation:?string}> $ingredients
     * @param list<array{instruction:string}> $steps
     */
    private function __construct(
        public string $title,
        public ?string $description,
        public array $ingredients,
        public array $steps,
    ) {}

    /** @param array<array-key, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        foreach (array_keys($payload) as $key) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Translation payload must contain named fields.');
            }
        }
        $title = self::requiredText($payload, 'title');
        if (mb_strlen($title) > 180) {
            throw new InvalidArgumentException('A translated recipe title must not exceed 180 characters.');
        }
        $ingredients = [];
        foreach (self::rows($payload, 'ingredients') as $row) {
            $ingredients[] = [
                'reference' => self::requiredText($row, 'reference'),
                'preparation' => self::optionalText($row, 'preparation'),
            ];
        }
        $steps = [];
        foreach (self::rows($payload, 'steps') as $row) {
            $steps[] = ['instruction' => self::requiredText($row, 'instruction')];
        }

        return new self($title, self::optionalText($payload, 'description'), $ingredients, $steps);
    }

    /** @param array<array-key, mixed> $row */
    private static function requiredText(array $row, string $key): string
    {
        return self::optionalText($row, $key) ?? throw new InvalidArgumentException(sprintf('Missing translation field "%s".', $key));
    }

    /** @param array<array-key, mixed> $row */
    private static function optionalText(array $row, string $key): ?string
    {
        $text = $row[$key] ?? null;
        if (null === $text) {
            return null;
        }
        if (!is_string($text)) {
            throw new InvalidArgumentException(sprintf('Invalid translation field "%s".', $key));
        }
        $text = trim($text);

        return '' === $text ? null : $text;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $payload, string $key): array
    {
        $rows = $payload[$key] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new InvalidArgumentException(sprintf('Invalid translation list "%s".', $key));
        }
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException(sprintf('Invalid translation row in "%s".', $key));
            }
            $result[] = $row;
        }

        return $result;
    }
}
