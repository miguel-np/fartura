<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Application;

use App\Recipe\Application\RecipeSlugGenerator;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use PHPUnit\Framework\TestCase;

final class RecipeSlugGeneratorTest extends TestCase
{
    public function testGeneratesReadableSlugFromLocalizedTitle(): void
    {
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::once())
            ->method('slugIsInUse')
            ->with('es', 'tarta-de-manzana')
            ->willReturn(false);

        $generator = new RecipeSlugGenerator($localizations);
        $slug = $generator->generate(
            'Tarta de manzana',
            'es',
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
        );

        self::assertSame('tarta-de-manzana', $slug->value());
    }

    public function testUsesStableRecipeIdentifierWhenBaseSlugIsReserved(): void
    {
        $recipeId = RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a');
        $suffix = substr(str_replace('-', '', $recipeId->value()), -8);
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::exactly(2))
            ->method('slugIsInUse')
            ->willReturnOnConsecutiveCalls(true, false);

        $generator = new RecipeSlugGenerator($localizations);
        $slug = $generator->generate('Tarta de manzana', 'es', $recipeId);

        self::assertSame('tarta-de-manzana-' . $suffix, $slug->value());
    }

    public function testFallsBackToLocalizedBaseWhenTitleHasNoAsciiSlug(): void
    {
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::once())
            ->method('slugIsInUse')
            ->with('gl', 'receita')
            ->willReturn(false);

        $generator = new RecipeSlugGenerator($localizations);
        $slug = $generator->generate(
            '!!!',
            'gl',
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
        );

        self::assertSame('receita', $slug->value());
    }
}
