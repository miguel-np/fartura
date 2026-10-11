<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Application;

use App\Recipe\Application\RecipeSlugGenerator;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use PHPUnit\Framework\TestCase;

final class RecipeSlugGeneratorTest extends TestCase
{
    public function testBuildsReadableSlugFromTitle(): void
    {
        $id = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations->expects(self::once())->method('slugIsInUse')->with('es', 'tarta-de-manzana')->willReturn(false);
        $recipes = $this->createMock(RecipeRepository::class);
        $recipes->expects(self::never())->method('slugExists');

        $slug = (new RecipeSlugGenerator($recipes, $localizations))->generate('Tarta de manzana', 'es', $id);

        self::assertSame('tarta-de-manzana', $slug->value());
    }

    public function testUsesStableRecipeIdentifierWhenBaseSlugIsReserved(): void
    {
        $id = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::exactly(2))
            ->method('slugIsInUse')
            ->willReturnOnConsecutiveCalls(true, false);
        $recipes = $this->createMock(RecipeRepository::class);
        $recipes->expects(self::never())->method('slugExists');

        $slug = (new RecipeSlugGenerator($recipes, $localizations))->generate('Tarta de manzana', 'es', $id);

        self::assertSame('tarta-de-manzana-' . substr(str_replace('-', '', $id->value()), -8), $slug->value());
    }

    public function testUsesLocalizedFallbackWhenTitleHasNoSlugCharacters(): void
    {
        $id = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations->expects(self::once())->method('slugIsInUse')->with('gl', 'receita')->willReturn(false);
        $recipes = $this->createMock(RecipeRepository::class);
        $recipes->expects(self::never())->method('slugExists');

        $slug = (new RecipeSlugGenerator($recipes, $localizations))->generate('!!!', 'gl', $id);

        self::assertSame('receita', $slug->value());
    }
}
