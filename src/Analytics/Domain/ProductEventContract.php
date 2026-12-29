<?php

declare(strict_types=1);

namespace App\Analytics\Domain;

use InvalidArgumentException;

final class ProductEventContract
{
    public const int SCHEMA_VERSION = 1;

    private const array EVENTS = [
        'recipe_impression' => [
            'required' => ['recipe_id', 'surface', 'locale'],
            'allowed' => ['recipe_id', 'surface', 'locale', 'rank'],
        ],
        'recipe_opened' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'homepage_recipe_clicked' => [
            'required' => ['recipe_id', 'surface', 'locale', 'rank'],
            'allowed' => ['recipe_id', 'surface', 'locale', 'rank'],
        ],
        'search_started' => [
            'required' => ['surface', 'locale'],
            'allowed' => ['surface', 'locale'],
        ],
        'search_no_results' => [
            'required' => ['surface', 'locale', 'result_count'],
            'allowed' => ['surface', 'locale', 'result_count'],
        ],
        'search_result_clicked' => [
            'required' => ['recipe_id', 'surface', 'locale', 'rank'],
            'allowed' => ['recipe_id', 'surface', 'locale', 'rank'],
        ],
        'autocomplete_selected' => [
            'required' => ['recipe_id', 'surface', 'locale', 'rank'],
            'allowed' => ['recipe_id', 'surface', 'locale', 'rank'],
        ],
        'favorite_added' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'favorite_removed' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'review_published' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'related_recipe_clicked' => [
            'required' => ['recipe_id', 'surface', 'locale', 'rank'],
            'allowed' => ['recipe_id', 'surface', 'locale', 'rank'],
        ],
        'author_profile_opened' => [
            'required' => ['locale'],
            'allowed' => ['locale'],
        ],
        'author_recipe_clicked' => [
            'required' => ['recipe_id', 'surface', 'locale', 'rank'],
            'allowed' => ['recipe_id', 'surface', 'locale', 'rank'],
        ],
        'collection_entered' => [
            'required' => ['locale'],
            'allowed' => ['collection_id', 'surface', 'locale'],
        ],
        'collection_exited' => [
            'required' => ['locale'],
            'allowed' => ['collection_id', 'surface', 'locale'],
        ],
        'recipe_shared' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'cooking_mode_started' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'cooking_mode_exited' => [
            'required' => ['recipe_id', 'locale'],
            'allowed' => ['recipe_id', 'locale'],
        ],
        'cooking_step_completed' => [
            'required' => ['recipe_id', 'locale', 'step_number'],
            'allowed' => ['recipe_id', 'locale', 'step_number'],
        ],
    ];

    private const array SURFACES = [
        'home',
        'search',
        'related',
        'favorites',
        'collection',
        'collections',
        'author_profile',
    ];

    private const array LOCALES = ['es', 'gl'];

    /**
     * @return array<string, int|string>
     */
    public static function normalize(string $eventName, int $schemaVersion, mixed $properties): array
    {
        if (self::SCHEMA_VERSION !== $schemaVersion) {
            throw new InvalidArgumentException('Unsupported product analytics schema version.');
        }

        if (!isset(self::EVENTS[$eventName])) {
            throw new InvalidArgumentException('Unsupported product analytics event.');
        }

        if (!is_array($properties) || array_is_list($properties)) {
            throw new InvalidArgumentException('Product analytics properties must be an object.');
        }

        $spec = self::EVENTS[$eventName];
        foreach (array_keys($properties) as $key) {
            if (!is_string($key) || !in_array($key, $spec['allowed'], true)) {
                throw new InvalidArgumentException('Unsupported product analytics property.');
            }
        }

        foreach ($spec['required'] as $required) {
            if (!array_key_exists($required, $properties)) {
                throw new InvalidArgumentException(sprintf('Missing required product analytics property "%s".', $required));
            }
        }

        $normalized = [];

        foreach ($properties as $key => $value) {
            $normalized[$key] = match ($key) {
                'recipe_id', 'collection_id' => self::uuid($value, $key),
                'surface' => self::surface($value),
                'locale' => self::locale($value),
                'rank' => self::boundedInt($value, $key, 1, 100),
                'result_count' => self::boundedInt($value, $key, 0, 200),
                'step_number' => self::boundedInt($value, $key, 1, 100),
                default => throw new InvalidArgumentException('Unsupported product analytics property.'),
            };
        }

        if ('author_recipe_clicked' === $eventName && 'author_profile' !== ($normalized['surface'] ?? null)) {
            throw new InvalidArgumentException('Author recipe click must originate from an author profile.');
        }

        return $normalized;
    }

    private static function uuid(mixed $value, string $property): string
    {
        if (!is_string($value) || !self::isCanonicalUuid($value)) {
            throw new InvalidArgumentException(sprintf('Product analytics property "%s" must be a valid UUID.', $property));
        }

        return strtolower($value);
    }

    private static function isCanonicalUuid(string $value): bool
    {
        $value = strtolower($value);

        return '00000000-0000-0000-0000-000000000000' === $value
            || 'ffffffff-ffff-ffff-ffff-ffffffffffff' === $value
            || 1 === preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){2}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $value);
    }

    private static function surface(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::SURFACES, true)) {
            throw new InvalidArgumentException('Product analytics surface is invalid.');
        }

        return $value;
    }

    private static function locale(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::LOCALES, true)) {
            throw new InvalidArgumentException('Product analytics locale is invalid.');
        }

        return $value;
    }

    private static function boundedInt(mixed $value, string $property, int $min, int $max): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new InvalidArgumentException(sprintf('Product analytics property "%s" must be an integer.', $property));
        }

        $value = (int) $value;
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('Product analytics property "%s" is outside the allowed range.', $property));
        }

        return $value;
    }
}
