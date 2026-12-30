<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http\Request;

use App\Recipe\Domain\Model\RecipeIngredient;

final class RecipeDraftFormNormalizer
{
    /**
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, valid: bool, quantityErrors: list<int>}
     */
    public function normalize(array $input): array
    {
        $valid = true;
        $quantityErrors = [];
        $payload = [
            'title' => $this->text($input, 'title', $valid),
            'slug' => $this->text($input, 'slug', $valid),
            'ingredients' => $this->ingredients($input, $valid, $quantityErrors),
            'steps' => $this->steps($input, $valid),
        ];
        foreach (['description', 'difficulty'] as $field) {
            $value = $this->text($input, $field, $valid);
            if ('' !== $value) {
                $payload[$field] = $value;
            }
        }
        foreach (['prepMinutes', 'cookMinutes', 'servings'] as $field) {
            $value = $this->number($input, $field, $valid);
            if ('' !== $value) {
                $payload[$field] = $value;
            }
        }

        return ['payload' => $payload, 'valid' => $valid, 'quantityErrors' => $quantityErrors];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int> $quantityErrors
     * @return list<array<string, string|bool>>
     */
    private function ingredients(array $input, bool &$valid, array &$quantityErrors): array
    {
        $result = [];
        foreach ($this->rows($input, 'ingredients', $valid) as $ingredient) {
            $reference = $this->text($ingredient, 'reference', $valid);
            $quantity = $this->text($ingredient, 'quantity', $valid);
            $unit = $this->text($ingredient, 'unit', $valid, 'unidad') ?: 'unidad';
            $preparation = $this->text($ingredient, 'preparation', $valid);
            $optional = $this->checkbox($ingredient['optional'] ?? null, $valid);
            if ('' === $reference) {
                if ('' === $quantity && 'unidad' === $unit && '' === $preparation && !$optional) {
                    continue;
                }
                $valid = false;
            }
            if ('' !== $quantity) {
                $canonical = str_replace(',', '.', $quantity);
                if (RecipeIngredient::isValidQuantity($canonical)) {
                    $quantity = $canonical;
                } else {
                    $valid = false;
                    $quantityErrors[] = count($result);
                }
            }
            $result[] = compact('reference', 'quantity', 'unit', 'preparation', 'optional');
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $input
     * @return list<array<string, string|int>>
     */
    private function steps(array $input, bool &$valid): array
    {
        $result = [];
        foreach ($this->rows($input, 'steps', $valid) as $step) {
            $instruction = $this->text($step, 'instruction', $valid);
            $durationSeconds = $this->number($step, 'durationSeconds', $valid);
            $temperatureCelsius = $this->number($step, 'temperatureCelsius', $valid);
            if ('' === $instruction) {
                if ('' === $durationSeconds && '' === $temperatureCelsius) {
                    continue;
                }
                $valid = false;
            }
            $result[] = compact('instruction', 'durationSeconds', 'temperatureCelsius');
        }

        return $result;
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key, bool &$valid, string $default = ''): string
    {
        $value = $input[$key] ?? $default;
        if (!is_string($value)) {
            $valid = false;

            return $default;
        }

        return trim($value);
    }

    /** @param array<string, mixed> $input */
    private function number(array $input, string $key, bool &$valid): int|string
    {
        $value = $input[$key] ?? '';
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            $valid = false;

            return '';
        }
        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        if (1 !== preg_match('/^[+-]?[0-9]+$/D', $value)) {
            $valid = false;

            return $value;
        }

        $digits = ltrim($value, '+-0');
        $canonical = (str_starts_with($value, '-') && '' !== $digits ? '-' : '') . ('' === $digits ? '0' : $digits);
        $integer = filter_var($canonical, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]]);
        if (false === $integer) {
            $valid = false;

            return $value;
        }

        return $integer;
    }

    /**
     * @param array<string, mixed> $input
     * @return list<array<string, mixed>>
     */
    private function rows(array $input, string $key, bool &$valid): array
    {
        $rows = $input[$key] ?? [];
        if (!is_array($rows)) {
            $valid = false;

            return [];
        }
        if (count($rows) > 100) {
            $valid = false;
        }
        $result = [];
        foreach (array_slice($rows, 0, 100) as $row) {
            if (!is_array($row)) {
                $valid = false;

                continue;
            }
            $fields = [];
            foreach ($row as $name => $value) {
                if (!is_string($name)) {
                    $valid = false;

                    continue;
                }
                $fields[$name] = $value;
            }
            $result[] = $fields;
        }

        return $result;
    }

    private function checkbox(mixed $value, bool &$valid): bool
    {
        if (in_array($value, [null, false, 0, '0', '', 'off', 'false'], true)) {
            return false;
        }
        if (in_array($value, [true, 1, '1', 'on', 'true'], true)) {
            return true;
        }
        $valid = false;

        return false;
    }
}
