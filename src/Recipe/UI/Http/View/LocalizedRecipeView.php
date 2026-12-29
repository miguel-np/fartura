<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http\View;

use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeVersion;
use UnexpectedValueException;

final readonly class LocalizedRecipeView
{
    /**
     * @param list<array{reference:string,quantity:?string,unit:string,preparation:?string,optional:bool}> $ingredients
     * @param list<array{instruction:string,durationSeconds:?int,temperatureCelsius:?int}> $steps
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

    public static function from(RecipeLocalization $localization, RecipeVersion $version): self
    {
        if ($localization->versionNumber() !== $version->versionNumber()
            || count($localization->ingredientText()) !== count($version->ingredients())
            || count($localization->stepText()) !== count($version->steps())) {
            throw new UnexpectedValueException('Recipe localization does not match the published version.');
        }

        $ingredientTranslations = [];
        foreach ($localization->ingredientText() as $ingredient) {
            $ingredientTranslations[$ingredient['position']] = $ingredient;
        }
        $ingredients = [];
        foreach ($version->ingredients() as $ingredient) {
            $text = $ingredientTranslations[$ingredient->position()] ?? throw new UnexpectedValueException('Missing localized recipe ingredient.');
            $ingredients[] = [
                'reference' => $text['reference'],
                'quantity' => $ingredient->quantity(),
                'unit' => $ingredient->unit(),
                'preparation' => $text['preparation'],
                'optional' => $ingredient->optional(),
            ];
        }

        $stepTranslations = [];
        foreach ($localization->stepText() as $step) {
            $stepTranslations[$step['position']] = $step['instruction'];
        }
        $steps = [];
        foreach ($version->steps() as $step) {
            $steps[] = [
                'instruction' => $stepTranslations[$step->position()] ?? throw new UnexpectedValueException('Missing localized recipe step.'),
                'durationSeconds' => $step->durationSeconds(),
                'temperatureCelsius' => $step->temperatureCelsius(),
            ];
        }

        return new self(
            $localization->title(),
            $localization->description(),
            $version->prepMinutes(),
            $version->cookMinutes(),
            $version->servings(),
            $version->difficulty(),
            $ingredients,
            $steps,
        );
    }
}
