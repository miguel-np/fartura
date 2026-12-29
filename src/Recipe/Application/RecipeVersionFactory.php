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
        return $this->fromInput(RecipeDraftInput::fromArray($payload), $versionNumber);
    }

    public function fromInput(RecipeDraftInput $input, int $versionNumber = 1): RecipeVersion
    {
        $version = RecipeVersion::draft(
            $versionNumber,
            $input->title,
            $input->description,
            $input->prepMinutes,
            $input->cookMinutes,
            $input->servings,
            $input->difficulty,
        );

        foreach ($input->ingredients as $position => $ingredient) {
            $version->addIngredient(new RecipeIngredient(
                $ingredient['reference'],
                $ingredient['quantity'],
                $ingredient['unit'],
                $ingredient['preparation'],
                $position + 1,
                $ingredient['optional'],
            ));
        }

        foreach ($input->steps as $position => $step) {
            $version->addStep(new RecipeStep(
                $position + 1,
                $step['instruction'],
                $step['durationSeconds'],
                $step['temperatureCelsius'],
            ));
        }

        return $version;
    }
}
