<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Application;

use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeSlugGenerator;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use PHPUnit\Framework\TestCase;

final class RecipeLocalizationFactoryTest extends TestCase
{
    public function testFirstLocalizedSlugIsGeneratedFromItsTitle(): void
    {
        $recipeId = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $recipe = $this->recipe($recipeId);
        $version = $recipe->versions()[0];

        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::once())
            ->method('findForVersionAndLocale')
            ->with($recipeId, 1, 'gl')
            ->willReturn(null);
        $localizations
            ->expects(self::once())
            ->method('reservedSlugForRecipe')
            ->with($recipeId, 'gl')
            ->willReturn(null);
        $localizations
            ->expects(self::once())
            ->method('slugIsInUse')
            ->with('gl', 'empanada-galega')
            ->willReturn(false);

        $factory = new RecipeLocalizationFactory($localizations, new RecipeSlugGenerator($localizations));
        $translation = $factory->create($recipe, $version, 'gl', [
            'title' => 'Empanada galega',
            'slug' => 'slug-supplied-by-client-is-ignored',
            'ingredients' => [['reference' => 'fariña', 'preparation' => '']],
            'steps' => [['instruction' => 'Amasar e fornear.']],
        ]);

        self::assertSame('empanada-galega', $translation->slug()->value());
    }

    public function testExistingLocalizedSlugRemainsStableAcrossVersions(): void
    {
        $recipeId = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $recipe = $this->recipe($recipeId);
        $version = $recipe->versions()[0];

        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::once())
            ->method('findForVersionAndLocale')
            ->with($recipeId, 1, 'gl')
            ->willReturn(null);
        $localizations
            ->expects(self::once())
            ->method('currentSlugForRecipe')
            ->with($recipeId, 'gl')
            ->willReturn('empanada-galega-original');
        $localizations->expects(self::never())->method('slugIsInUse');

        $factory = new RecipeLocalizationFactory($localizations, new RecipeSlugGenerator($localizations));
        $translation = $factory->create($recipe, $version, 'gl', [
            'title' => 'Empanada galega revisada',
            'ingredients' => [['reference' => 'fariña', 'preparation' => '']],
            'steps' => [['instruction' => 'Amasar e fornear.']],
        ]);

        self::assertSame('empanada-galega-original', $translation->slug()->value());
    }

    private function recipe(RecipeId $recipeId): Recipe
    {
        $version = RecipeVersion::draft(1, 'Empanada es');
        $version->addIngredient(new RecipeIngredient('harina', '500', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Amasar y hornear.'));

        return Recipe::create($recipeId, Slug::fromString('empanada-es'), 'editor-1', $version);
    }
}
