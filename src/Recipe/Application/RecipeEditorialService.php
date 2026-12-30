<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Exception\RecipeVersionConflict;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Repository\RecipeRepository;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/** Shared editorial mutations; authorization is explicit and persistence owns transactions. */
final readonly class RecipeEditorialService
{
    public function __construct(
        private RecipeRepository $recipes,
        private RecipeVersionFactory $versionFactory,
        private RecipeLocalizationFactory $localizationFactory,
        private RecipeSlugGenerator $slugGenerator,
    ) {}

    public function create(RecipeEditorialActor $actor, RecipeDraftInput $input, bool $publishImmediately = false): Recipe
    {
        $version = $this->versionFactory->fromInput($input);
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = Recipe::create(
            $recipeId,
            $this->slugGenerator->generate($version->title(), 'es', $recipeId),
            $actor->userId,
            $version,
        );

        if ($publishImmediately) {
            $this->publishPrimary($actor, $recipe, $version->versionNumber());
        } else {
            $this->recipes->save($recipe);
        }

        return $recipe;
    }

    public function appendVersion(RecipeEditorialActor $actor, Recipe $recipe, int $expectedLatestVersion, RecipeDraftInput $input, bool $publishImmediately = false): void
    {
        $actor->assertMayManage($recipe);
        $latest = $this->latestVersion($recipe, $expectedLatestVersion);
        $next = $this->versionFactory->fromInput($input, $latest->versionNumber() + 1);
        $recipe->addVersion($next);
        $this->recipes->saveNewVersion($recipe, $expectedLatestVersion, $publishImmediately ? 'es' : null);
    }

    public function publishPrimary(RecipeEditorialActor $actor, Recipe $recipe, int $expectedVersion): void
    {
        $actor->assertMayManage($recipe);
        $version = $this->latestVersion($recipe, $expectedVersion);
        $recipe->publishVersion($version->versionNumber());
        $this->recipes->publish($recipe, $version->versionNumber(), 'es');
    }

    public function saveTranslation(RecipeEditorialActor $actor, Recipe $recipe, int $expectedVersion, string $locale, RecipeTranslationInput $input): RecipeLocalization
    {
        $actor->assertMayManage($recipe);
        $version = $this->latestVersion($recipe, $expectedVersion);
        $translation = $this->localizationFactory->fromInput($recipe, $version, $locale, $input);
        $this->recipes->saveTranslation($recipe, $translation);

        return $translation;
    }

    public function saveAndPublishTranslation(RecipeEditorialActor $actor, Recipe $recipe, int $expectedVersion, string $locale, RecipeTranslationInput $input): void
    {
        $actor->assertMayManage($recipe);
        $version = $this->latestVersion($recipe, $expectedVersion);
        $translation = $this->localizationFactory->fromInput($recipe, $version, $locale, $input);
        $this->prepareTranslationPublication($recipe, $version);
        $this->recipes->saveTranslation($recipe, $translation, true);
    }

    public function publishTranslation(RecipeEditorialActor $actor, Recipe $recipe, int $expectedVersion, string $locale): void
    {
        $actor->assertMayManage($recipe);
        $version = $this->latestVersion($recipe, $expectedVersion);
        $this->prepareTranslationPublication($recipe, $version);
        $this->recipes->publish($recipe, $version->versionNumber(), $locale);
    }

    private function prepareTranslationPublication(Recipe $recipe, RecipeVersion $version): void
    {
        if (RecipeStatus::Draft === $version->status()) {
            $recipe->publishVersion($version->versionNumber());
        } elseif (RecipeStatus::Published !== $version->status()) {
            throw new RecipeEditorialVersionNotCurrent('Only the current recipe version can be published.');
        }
    }

    private function latestVersion(Recipe $recipe, int $expectedVersion): RecipeVersion
    {
        $versions = $recipe->versions();
        if ([] === $versions) {
            throw new InvalidArgumentException('Recipe has no versions.');
        }

        $latest = $versions[count($versions) - 1];
        if ($latest->versionNumber() !== $expectedVersion) {
            throw new RecipeVersionConflict($latest->versionNumber());
        }

        return $latest;
    }
}
