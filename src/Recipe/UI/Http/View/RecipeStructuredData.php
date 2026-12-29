<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http\View;

use App\Recipe\Domain\Model\RecipeLocalization;

final class RecipeStructuredData
{
    /** @return array<string, mixed> */
    public function build(LocalizedRecipeView $recipe, string $canonical, RecipeLocalization $localization, ?string $authorName, ?string $coverImageUrl): array
    {
        $minutes = ($recipe->prepMinutes ?? 0) + ($recipe->cookMinutes ?? 0);
        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $recipe->title,
            'description' => $recipe->description,
            'url' => $canonical,
            'recipeYield' => null === $recipe->servings ? null : (string) $recipe->servings,
            'totalTime' => $minutes > 0 ? 'PT' . $minutes . 'M' : null,
            'recipeIngredient' => array_map(
                static fn(array $ingredient): string => trim(($ingredient['quantity'] ?? '') . ' ' . $ingredient['unit'] . ' ' . $ingredient['reference']),
                $recipe->ingredients,
            ),
            'recipeInstructions' => array_map(
                static fn(array $step, int $index): array => [
                    '@type' => 'HowToStep',
                    'position' => $index + 1,
                    'text' => $step['instruction'],
                ],
                $recipe->steps,
                array_keys($recipe->steps),
            ),
        ];
        if (null !== $authorName && '' !== trim($authorName)) {
            $jsonLd['author'] = ['@type' => 'Person', 'name' => $authorName];
        }
        if (null !== $coverImageUrl) {
            $jsonLd['image'] = [$coverImageUrl];
        }
        if (null !== $localization->publishedAt()) {
            $jsonLd['datePublished'] = $localization->publishedAt()->format(DATE_ATOM);
        }
        if (null !== $localization->modifiedAt()) {
            $jsonLd['dateModified'] = $localization->modifiedAt()->format(DATE_ATOM);
        }

        return $jsonLd;
    }
}
