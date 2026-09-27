<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Domain\Model;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Model\RecipeStatus;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecipeTest extends TestCase
{
    public function testPublishedVersionIsReturned(): void
    {
        $version = RecipeVersion::draft(1, 'Tortilla');
        $version->addIngredient(new RecipeIngredient('potato', '500', 'g', null, 1, false));
        $version->addIngredient(new RecipeIngredient('egg', '4', 'unit', null, 2, false));
        $version->addStep(new RecipeStep(1, 'Cocer las patatas.'));
        $version->publish();

        $recipe = Recipe::create(
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
            Slug::fromString('tortilla-de-patata'),
            'editor-1',
            $version,
        );

        self::assertSame(RecipeStatus::Published, $recipe->publishedVersion()?->status());
    }

    public function testCannotPublishIncompleteVersion(): void
    {
        $version = RecipeVersion::draft(1, 'Tortilla');

        $this->expectException(InvalidArgumentException::class);

        $version->publish();
    }
}
