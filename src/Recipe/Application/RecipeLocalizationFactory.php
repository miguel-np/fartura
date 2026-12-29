<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use InvalidArgumentException;

final readonly class RecipeLocalizationFactory
{
    public function __construct(
        private RecipeLocalizationRepository $localizations,
        private RecipeSlugGenerator $slugGenerator,
    ) {}

    /**
     * @param array<array-key, mixed> $payload
     */
    public function create(Recipe $recipe, RecipeVersion $version, string $locale, array $payload): RecipeLocalization
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        return $this->fromInput($recipe, $version, $locale, RecipeTranslationInput::fromArray($payload));
    }

    public function fromInput(Recipe $recipe, RecipeVersion $version, string $locale, RecipeTranslationInput $input): RecipeLocalization
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }
        $title = $input->title;

        $existingLocalization = $this->localizations->findForVersionAndLocale(
            $recipe->id(),
            $version->versionNumber(),
            $locale,
        );
        $slug = $existingLocalization?->slug()->value()
            ?? ('es' === $locale
                ? $recipe->slug()->value()
                : ($this->localizations->reservedSlugForRecipe($recipe->id(), $locale)
                    ?? $this->slugGenerator->generate($title, $locale, $recipe->id())->value()));

        $versionIngredients = $version->ingredients();
        if (count($input->ingredients) !== count($versionIngredients)) {
            throw new InvalidArgumentException('Every recipe ingredient needs a translation.');
        }
        $ingredients = [];
        foreach ($input->ingredients as $index => $ingredient) {
            $ingredients[] = [
                'position' => $versionIngredients[$index]->position(),
                'reference' => $ingredient['reference'],
                'preparation' => $ingredient['preparation'],
            ];
        }

        $versionSteps = $version->steps();
        if (count($input->steps) !== count($versionSteps)) {
            throw new InvalidArgumentException('Every recipe step needs a translation.');
        }
        $steps = [];
        foreach ($input->steps as $index => $step) {
            $steps[] = [
                'position' => $versionSteps[$index]->position(),
                'instruction' => $step['instruction'],
            ];
        }

        return new RecipeLocalization(
            $recipe->id(),
            $version->versionNumber(),
            $locale,
            Slug::fromString($slug),
            $title,
            $input->description,
            $ingredients,
            $steps,
        );
    }
}
