<?php

declare(strict_types=1);

namespace App\Tests\Unit\Analytics;

use App\Analytics\Domain\ProductEventContract;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ProductEventContractTest extends TestCase
{
    public function testValidEventIsNormalizedWithoutUnexpectedProperties(): void
    {
        $recipeId = Uuid::v7()->toRfc4122();

        self::assertSame(
            [
                'recipe_id' => strtolower($recipeId),
                'surface' => 'search',
                'locale' => 'es',
                'rank' => 3,
            ],
            ProductEventContract::normalize('search_result_clicked', 1, [
                'recipe_id' => $recipeId,
                'surface' => 'search',
                'locale' => 'es',
                'rank' => '3',
            ]),
        );
    }

    public function testSupportsPrivacyMinimizedAuthorProfileEvents(): void
    {
        $recipeId = Uuid::v7()->toRfc4122();

        self::assertSame(
            ['locale' => 'gl'],
            ProductEventContract::normalize('author_profile_opened', 1, ['locale' => 'gl']),
        );
        self::assertSame(
            [
                'recipe_id' => strtolower($recipeId),
                'surface' => 'author_profile',
                'locale' => 'es',
                'rank' => 1,
            ],
            ProductEventContract::normalize('author_recipe_clicked', 1, [
                'recipe_id' => $recipeId,
                'surface' => 'author_profile',
                'locale' => 'es',
                'rank' => 1,
            ]),
        );
    }

    public function testAuthorRecipeClickRequiresAuthorProfileSurface(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProductEventContract::normalize('author_recipe_clicked', 1, [
            'recipe_id' => Uuid::v7()->toRfc4122(),
            'surface' => 'related',
            'locale' => 'es',
            'rank' => 1,
        ]);
    }

    public function testAuthorProfileOpenDoesNotAcceptAuthorIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProductEventContract::normalize('author_profile_opened', 1, [
            'locale' => 'es',
            'author_id' => Uuid::v7()->toRfc4122(),
        ]);
    }

    public function testRejectsUnknownPropertyAndPersonalData(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProductEventContract::normalize('search_started', 1, [
            'surface' => 'search',
            'locale' => 'es',
            'email' => 'user@example.test',
        ]);
    }

    public function testRejectsUnsupportedEventSchemaVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProductEventContract::normalize('search_started', 2, [
            'surface' => 'search',
            'locale' => 'es',
        ]);
    }
}
