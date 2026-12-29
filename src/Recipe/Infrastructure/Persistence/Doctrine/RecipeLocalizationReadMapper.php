<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\Slug;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use DateTimeImmutable;
use UnexpectedValueException;

final class RecipeLocalizationReadMapper
{
    /** @param array<string, mixed> $row */
    public static function map(array $row): RecipeLocalization
    {
        $publishedAt = ReadRow::nullableString($row, 'published_at');
        $modifiedAt = ReadRow::nullableString($row, 'modified_at');

        return new RecipeLocalization(
            RecipeId::fromString(ReadRow::string($row, 'recipe_id')),
            ReadRow::integer($row, 'version_number', 1),
            ReadRow::string($row, 'locale'),
            Slug::fromString(ReadRow::string($row, 'slug')),
            ReadRow::string($row, 'title'),
            ReadRow::nullableString($row, 'description'),
            self::ingredientText(ReadRow::string($row, 'ingredient_text')),
            self::stepText(ReadRow::string($row, 'step_text')),
            ReadRow::boolean($row, 'is_published'),
            null === $publishedAt ? null : new DateTimeImmutable($publishedAt),
            null === $modifiedAt ? null : new DateTimeImmutable($modifiedAt),
        );
    }

    /** @return list<array{position: int, reference: string, preparation: ?string}> */
    private static function ingredientText(string $json): array
    {
        $rows = self::decodeRows($json);
        $ingredients = [];
        foreach ($rows as $row) {
            $ingredients[] = [
                'position' => ReadRow::integer($row, 'position', 1),
                'reference' => ReadRow::string($row, 'reference'),
                'preparation' => ReadRow::nullableString($row, 'preparation'),
            ];
        }

        return $ingredients;
    }

    /** @return list<array{position: int, instruction: string}> */
    private static function stepText(string $json): array
    {
        $rows = self::decodeRows($json);
        $steps = [];
        foreach ($rows as $row) {
            $steps[] = [
                'position' => ReadRow::integer($row, 'position', 1),
                'instruction' => ReadRow::string($row, 'instruction'),
            ];
        }

        return $steps;
    }

    /** @return list<array<string, mixed>> */
    private static function decodeRows(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new UnexpectedValueException('Invalid localization text list.');
        }
        $rows = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                throw new UnexpectedValueException('Invalid localization text entry.');
            }
            $fields = [];
            foreach ($row as $key => $value) {
                if (!is_string($key)) {
                    throw new UnexpectedValueException('Invalid localization field.');
                }
                $fields[$key] = $value;
            }
            $rows[] = $fields;
        }

        return $rows;
    }
}
