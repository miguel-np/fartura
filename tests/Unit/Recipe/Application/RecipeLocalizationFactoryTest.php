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
use App\Recipe\Domain\Repository\RecipeRepository;
use PHPUnit\Framework\TestCase;

final class RecipeLocalizationFactoryTest extends TestCase
{
    public function testNewTranslationUsesTitleInsteadOfClientSlug(): void
    {
        $id = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $recipe = $this->recipe($id);
        $version = $recipe->versions()[0];

        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations->expects(self::once())->method('findForVersionAndLocale')->with($id, 1, 'gl')->willReturn(null);
        $localizations->expects(self::once())->method('reservedSlugForRecipe')->with($id, 'gl')->willReturn(null);
        $localizations->expects(self::once())->method('slugIsInUse')->with('gl', 'empanada-galega')->willReturn(false);
        $recipes = $this->createMock(RecipeRepository::class);
        $recipes->expects(self::never())->method('slugExists');

        $factory = new RecipeLocalizationFactory($localizations, new RecipeSlugGenerator($recipes, $localizations));
        $translation = $factory->create($recipe, $version, 'gl', [
            'title' => 'Empanada galega',
            'slug' => 'custom-slug-must-be-ignored',
            'ingredients' => [['reference' => 'fariña', 'preparation' => '']],
            'steps' => [['instruction' => 'Amasar e fornear.']],
        ]);

        self::assertSame('empanada-galega', $translation->slug()->value());
    }

    public function testExistingLocalizedReservationKeepsSlugStableAcrossVersions(): void
    {
        $id = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $recipe = $this->recipe($id);
        $version = $recipe->versions()[0];

        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations->expects(self::once())->method('findForVersionAndLocale')->with($id, 1, 'gl')->willReturn(null);
        $localizations->expects(self::once())->method('reservedSlugForRecipe')->with($id, 'gl')->willReturn('empanada-galega-original');
        $localizations->expects(self::never())->method('slugIsInUse');
        $recipes = $this->createMock(RecipeRepository::class);
        $recipes->expects(self::never())->method('slugExists');

        $factory = new RecipeLocalizationFactory($localizations, new RecipeSlugGenerator($recipes, $localizations));
        $translation = $factory->create($recipe, $version, 'gl', [
            'title' => 'Empanada galega revisada',
            'ingredients' => [['reference' => 'fariña', 'preparation' => '']],
            'steps' => [['instruction' => 'Amasar e fornear.']],
        ]);

        self::assertSame('empanada-galega-original', $translation->slug()->value());
    }

    private function recipe(RecipeId $id): Recipe
    {
        $version = RecipeVersion::draft(1, 'Empanada es');
        $version->addIngredient(new RecipeIngredient('harina', '500', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Amasar y hornear.'));

        return Recipe::create($id, Slug::fromString('empanada-es'), 'editor-1', $version);
    }
}
