<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http\Request;

final class RecipeTranslationFormNormalizer
{
    /**
     * @param array<string, mixed> $input
     * @return array{payload:array{title:string,description:string,ingredients:list<array{reference:string,preparation:string}>,steps:list<array{instruction:string}>},valid:bool}
     */
    public function normalize(array $input, int $ingredientCount, int $stepCount): array
    {
        $valid = true;
        $ingredients = [];
        foreach ($this->rows($input, 'ingredients', $ingredientCount, $valid) as $row) {
            $ingredients[] = [
                'reference' => $this->text($row, 'reference', $valid),
                'preparation' => $this->text($row, 'preparation', $valid),
            ];
        }
        $steps = [];
        foreach ($this->rows($input, 'steps', $stepCount, $valid) as $row) {
            $steps[] = ['instruction' => $this->text($row, 'instruction', $valid)];
        }
        $payload = [
            'title' => $this->text($input, 'title', $valid),
            'description' => $this->text($input, 'description', $valid),
            'ingredients' => $ingredients,
            'steps' => $steps,
        ];

        return ['payload' => $payload, 'valid' => $valid];
    }

    /**
     * @param array<string, mixed> $input
     * @return list<array<array-key, mixed>>
     */
    private function rows(array $input, string $key, int $expected, bool &$valid): array
    {
        $rows = $input[$key] ?? [];
        if (!is_array($rows)) {
            $rows = [];
            $valid = false;
        }
        if (!array_is_list($rows) || count($rows) !== $expected) {
            $valid = false;
        }
        $result = [];
        // Preserve the submitted text at its original index and render all required fields.
        for ($i = 0; $i < $expected; ++$i) {
            $row = $rows[$i] ?? null;
            if (!is_array($row)) {
                $valid = false;
                $row = [];
            }
            $result[] = $row;
        }

        return $result;
    }

    /** @param array<array-key, mixed> $row */
    private function text(array $row, string $key, bool &$valid): string
    {
        $value = $row[$key] ?? '';
        if (!is_string($value)) {
            $valid = false;

            return '';
        }

        return trim($value);
    }
}
