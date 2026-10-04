<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use InvalidArgumentException;

final class RecipeLocalizationFactory
{
    /**
     * @param array<string,mixed> $payload
     */
    public function create(Recipe $recipe, RecipeVersion $version, string $locale, array $payload): RecipeLocalization
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        $slug = trim((string) ($payload['slug'] ?? ($locale === 'es' ? $recipe->slug()->value() : '')));
        $title = trim((string) ($payload['title'] ?? ''));
        if ('' === $slug || '' === $title) {
            throw new InvalidArgumentException('A translated recipe needs a slug and title.');
        }

        $rawIngredients = $payload['ingredients'] ?? [];
        if (!is_array($rawIngredients) || count($rawIngredients) !== count($version->ingredients())) {
            throw new InvalidArgumentException('Every recipe ingredient needs a translation.');
        }

        $ingredients = [];
        foreach (array_values($rawIngredients) as $index => $rawIngredient) {
            if (!is_array($rawIngredient)) {
                throw new InvalidArgumentException('Recipe ingredient translation is invalid.');
            }
            $baseIngredient = $version->ingredients()[$index];
            $reference = trim((string) ($rawIngredient['reference'] ?? ''));
            if ('' === $reference) {
                throw new InvalidArgumentException('Recipe ingredient translation is invalid.');
            }

            $preparation = trim((string) ($rawIngredient['preparation'] ?? ''));
            $ingredients[] = [
                'position' => $baseIngredient->position(),
                'reference' => $reference,
                'preparation' => '' === $preparation ? null : $preparation,
            ];
        }

        $rawSteps = $payload['steps'] ?? [];
        if (!is_array($rawSteps) || count($rawSteps) !== count($version->steps())) {
            throw new InvalidArgumentException('Every recipe step needs a translation.');
        }

        $steps = [];
        foreach (array_values($rawSteps) as $index => $rawStep) {
            if (!is_array($rawStep)) {
                throw new InvalidArgumentException('Recipe step translation is invalid.');
            }
            $instruction = trim((string) ($rawStep['instruction'] ?? ''));
            if ('' === $instruction) {
                throw new InvalidArgumentException('Recipe step translation is invalid.');
            }
            $steps[] = [
                'position' => $version->steps()[$index]->position(),
                'instruction' => $instruction,
            ];
        }

        $description = trim((string) ($payload['description'] ?? ''));

        return new RecipeLocalization(
            $recipe->id(),
            $version->versionNumber(),
            $locale,
            Slug::fromString($slug),
            $title,
            '' === $description ? null : $description,
            $ingredients,
            $steps,
        );
    }
}
