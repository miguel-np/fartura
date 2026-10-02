<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;

final class RecipeVersionFactory
{
    /**
     * @param array<string, mixed> $payload
     */
    public function draftVersion(array $payload, int $versionNumber = 1): RecipeVersion
    {
        $version = RecipeVersion::draft(
            $versionNumber,
            trim((string) ($payload['title'] ?? '')),
            isset($payload['description']) ? (string) $payload['description'] : null,
            isset($payload['prepMinutes']) ? (int) $payload['prepMinutes'] : null,
            isset($payload['cookMinutes']) ? (int) $payload['cookMinutes'] : null,
            isset($payload['servings']) ? (int) $payload['servings'] : null,
            isset($payload['difficulty']) ? (string) $payload['difficulty'] : null,
        );

        foreach (($payload['ingredients'] ?? []) as $position => $ingredient) {
            if (!is_array($ingredient)) {
                continue;
            }

            $version->addIngredient(new RecipeIngredient(
                (string) ($ingredient['reference'] ?? ''),
                isset($ingredient['quantity']) && '' !== (string) $ingredient['quantity'] ? (string) $ingredient['quantity'] : null,
                (string) ($ingredient['unit'] ?? 'unidad'),
                isset($ingredient['preparation']) ? (string) $ingredient['preparation'] : null,
                (int) $position + 1,
                (bool) ($ingredient['optional'] ?? false),
            ));
        }

        foreach (($payload['steps'] ?? []) as $position => $step) {
            if (!is_array($step)) {
                continue;
            }

            $version->addStep(new RecipeStep(
                (int) $position + 1,
                (string) ($step['instruction'] ?? ''),
                isset($step['durationSeconds']) && '' !== (string) $step['durationSeconds'] ? (int) $step['durationSeconds'] : null,
                isset($step['temperatureCelsius']) && '' !== (string) $step['temperatureCelsius'] ? (int) $step['temperatureCelsius'] : null,
            ));
        }

        return $version;
    }
}
