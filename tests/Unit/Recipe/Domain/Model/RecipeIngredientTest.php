<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Domain\Model;

use App\Recipe\Domain\Model\RecipeIngredient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecipeIngredientTest extends TestCase
{
    public function testRejectsNegativeQuantity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecipeIngredient('tomato', '-2', 'unit', null, 1, false);
    }

    public function testStoresStructuredFields(): void
    {
        $ingredient = new RecipeIngredient('tomato', '2', 'unit', 'ripe', 1, false);

        self::assertSame('tomato', $ingredient->ingredientReference());
        self::assertSame('2', $ingredient->quantity());
        self::assertSame('unit', $ingredient->unit());
        self::assertSame('ripe', $ingredient->preparation());
    }
}
