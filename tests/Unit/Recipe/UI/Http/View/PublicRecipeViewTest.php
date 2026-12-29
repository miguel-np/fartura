<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\UI\Http\View;

use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\UI\Http\View\LocalizedRecipeView;
use App\Recipe\UI\Http\View\RecipeStructuredData;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class PublicRecipeViewTest extends TestCase
{
    public function testPresentationRetainsTranslatedContentAndCanonicalRecipeMetadata(): void
    {
        $version = $this->version();
        $localization = $this->localization();
        $view = LocalizedRecipeView::from($localization, $version);
        self::assertSame('Empanada galega', $view->title);
        self::assertSame('450.125', $view->ingredients[0]['quantity']);
        self::assertSame('fariña', $view->ingredients[0]['reference']);
        self::assertSame('mesturada', $view->ingredients[0]['preparation']);
        self::assertTrue($view->ingredients[1]['optional']);
        self::assertSame('Amasar.', $view->steps[0]['instruction']);
        self::assertSame(120, $view->steps[0]['durationSeconds']);
        self::assertSame(180, $view->steps[0]['temperatureCelsius']);
        $json = (new RecipeStructuredData())->build($view, 'https://example.test/gl/receitas/empanada', $localization, 'Autora', 'https://example.test/media/cover');
        self::assertSame('Recipe', $json['@type']);
        self::assertSame('Empanada galega', $json['name']);
        self::assertSame('PT30M', $json['totalTime']);
        self::assertSame('4', $json['recipeYield']);
        self::assertSame(['450.125 g fariña', 'unidade sal'], $json['recipeIngredient']);
        self::assertSame([['@type' => 'HowToStep', 'position' => 1, 'text' => 'Amasar.']], $json['recipeInstructions']);
        self::assertSame(['@type' => 'Person', 'name' => 'Autora'], $json['author']);
        self::assertSame(['https://example.test/media/cover'], $json['image']);
        self::assertSame('2026-01-01T10:00:00+00:00', $json['datePublished']);
        self::assertSame('2026-01-02T10:00:00+00:00', $json['dateModified']);
    }

    #[DataProvider('invalidTranslations')]
    public function testIncompleteOrMismatchedTranslationDoesNotCreatePublicView(string $case): void
    {
        $this->expectException(UnexpectedValueException::class);
        LocalizedRecipeView::from($this->localization($case), $this->version());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTranslations(): iterable
    {
        foreach (['version', 'missing ingredient', 'extra ingredient', 'wrong step'] as $case) {
            yield $case => [$case];
        }
    }

    private function version(): RecipeVersion
    {
        $version = RecipeVersion::draft(1, 'Empanada', null, 10, 20, 4, 'easy');
        $version->addIngredient(new RecipeIngredient('harina', '450.125', 'g', null, 1, false));
        $version->addIngredient(new RecipeIngredient('sal', null, 'unidade', null, 2, true));
        $version->addStep(new RecipeStep(1, 'Amasar.', 120, 180));

        return $version;
    }

    private function localization(string $case = ''): RecipeLocalization
    {
        $ingredients = [
            ['position' => 1, 'reference' => 'fariña', 'preparation' => 'mesturada'],
            ['position' => 2, 'reference' => 'sal', 'preparation' => null],
        ];
        if ('missing ingredient' === $case) {
            array_pop($ingredients);
        } elseif ('extra ingredient' === $case) {
            $ingredients[] = ['position' => 3, 'reference' => 'extra', 'preparation' => null];
        }

        return new RecipeLocalization(
            RecipeId::fromString('a5dc3330-8d54-4806-a6cb-f5b9cb034ab0'),
            'version' === $case ? 2 : 1,
            'gl',
            Slug::fromString('empanada'),
            'Empanada galega',
            'Receita galega.',
            $ingredients,
            [['position' => 'wrong step' === $case ? 2 : 1, 'instruction' => 'Amasar.']],
            true,
            new DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            new DateTimeImmutable('2026-01-02T10:00:00+00:00'),
        );
    }
}
