<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Repository;

use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeSitemapEntry;

interface RecipeLocalizationRepository
{
    public function save(RecipeLocalization $localization): void;

    public function publish(RecipeId $recipeId, int $versionNumber, string $locale): void;

    public function findPublishedBySlug(string $locale, string $slug): ?RecipeLocalization;

    public function findForVersionAndLocale(RecipeId $recipeId, int $versionNumber, string $locale): ?RecipeLocalization;

    /** @return array<string, RecipeLocalization> keyed by locale */
    public function findPublishedTranslationsForRecipe(RecipeId $recipeId, int $versionNumber): array;

    /** @return list<RecipeLocalization> */
    public function findLatestPublished(string $locale, int $limit = 12): array;

    /** Returns the current published slug for an old slug, without redirect chains. */
    public function currentPublishedSlugForAlias(string $locale, string $slug): ?string;

    /** @return list<RecipeSitemapEntry> */
    public function findPublishedSitemapPage(string $locale, int $limit, int $offset): array;

    public function countPublished(string $locale): int;
}
