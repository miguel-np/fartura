<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Domain\Model;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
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

        $recipe = Recipe::create(
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
            Slug::fromString('tortilla-de-patata'),
            'editor-1',
            $version,
        );
        $recipe->publishVersion(1);

        self::assertSame(RecipeStatus::Published, $recipe->publishedVersion()?->status());
    }

    public function testArchivingRecipeWithdrawsAllVersionsAndAllowsRepublishingLatestVersion(): void
    {
        $first = RecipeVersion::draft(1, 'Tortilla');
        $first->addIngredient(new RecipeIngredient('potato', '500', 'g', null, 1, false));
        $first->addStep(new RecipeStep(1, 'Cocer las patatas.'));

        $second = RecipeVersion::draft(2, 'Tortilla revisada');
        $second->addIngredient(new RecipeIngredient('potato', '450', 'g', null, 1, false));
        $second->addStep(new RecipeStep(1, 'Cocer las patatas suavemente.'));

        $recipe = Recipe::create(
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
            Slug::fromString('tortilla-de-patata'),
            'editor-1',
            $first,
        );
        $recipe->publishVersion(1);
        $recipe->addVersion($second);

        $recipe->archive();

        self::assertNull($recipe->publishedVersion());
        self::assertSame(RecipeStatus::Archived, $first->status());
        self::assertSame(RecipeStatus::Archived, $second->status());

        // Republishing uses the normal publication invariant and restores a public version.
        $recipe->publishVersion(2);

        self::assertSame(RecipeStatus::Archived, $first->status());
        self::assertSame(RecipeStatus::Published, $recipe->publishedVersion()?->status());
        self::assertSame(2, $recipe->publishedVersion()?->versionNumber());

        // Archiving is safe to retry and does not erase recipe history.
        $recipe->archive();
        self::assertNull($recipe->publishedVersion());
        self::assertCount(2, $recipe->versions());
    }

    public function testPublishingNewVersionArchivesPreviousVersion(): void
    {
        $first = RecipeVersion::draft(1, 'Tortilla');
        $first->addIngredient(new RecipeIngredient('potato', '500', 'g', null, 1, false));
        $first->addStep(new RecipeStep(1, 'Cocer las patatas.'));

        $second = RecipeVersion::draft(2, 'Tortilla revisada');
        $second->addIngredient(new RecipeIngredient('potato', '450', 'g', null, 1, false));
        $second->addStep(new RecipeStep(1, 'Cocer las patatas suavemente.'));

        $recipe = Recipe::create(
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
            Slug::fromString('tortilla-de-patata'),
            'editor-1',
            $first,
        );
        $recipe->addVersion($second);
        $recipe->publishVersion(1);
        $recipe->publishVersion(2);

        self::assertSame(RecipeStatus::Archived, $first->status());
        self::assertSame(RecipeStatus::Published, $second->status());
    }

    public function testCannotPublishIncompleteVersion(): void
    {
        $version = RecipeVersion::draft(1, 'Tortilla');

        $this->expectException(InvalidArgumentException::class);

        $version->publish();
    }


    public function testCanAttachAndDetachCoverMedia(): void
    {
        $version = RecipeVersion::draft(1, 'Tortilla');

        $recipe = Recipe::create(
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
            Slug::fromString('tortilla-de-patata'),
            'editor-1',
            $version,
        );

        $recipe->attachCoverMedia('01j7media-asset-0000-0000-000000000001');
        self::assertSame('01j7media-asset-0000-0000-000000000001', $recipe->coverMediaId());

        $recipe->detachCoverMedia();
        self::assertNull($recipe->coverMediaId());
    }

    public function testRejectsEmptyCoverMediaId(): void
    {
        $version = RecipeVersion::draft(1, 'Tortilla');

        $recipe = Recipe::create(
            RecipeId::fromString('6f2c9b0c-4b7f-4fb9-a8b9-08f0d9ef6d1a'),
            Slug::fromString('tortilla-de-patata'),
            'editor-1',
            $version,
        );

        $this->expectException(InvalidArgumentException::class);

        $recipe->attachCoverMedia(' ');
    }

    public function testRejectsInvalidRecipeId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RecipeId::fromString('not-an-id');
    }
}
