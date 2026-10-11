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

    /**
     * Resolve a public recipe URL from the interface locale, optionally pinning
     * the content locale to disambiguate same-slug translations.
     */
    public function findPublishedBySlugForAccess(string $interfaceLocale, string $slug, ?string $contentLocale = null): ?RecipeLocalization;

    public function findForVersionAndLocale(RecipeId $recipeId, int $versionNumber, string $locale): ?RecipeLocalization;

    /** Returns whether the locale already reserves this slug, including historical aliases. */
    public function slugIsInUse(string $locale, string $slug): bool;

    /** Returns the current slug reservation for a recipe, including while its content is archived. */
    public function currentSlugForRecipe(RecipeId $recipeId, string $locale): ?string;

    /** @return array<string, RecipeLocalization> keyed by locale */
    public function findPublishedTranslationsForRecipe(RecipeId $recipeId, int $versionNumber): array;

    /** @return list<RecipeLocalization> */
    public function findLatestPublished(string $locale, int $limit = 12): array;

    /**
     * Select one published translation per recipe for a UI locale.
     *
     * The preferred UI locale is used only to choose the best representation;
     * it is never a visibility filter.
     *
     * @return list<RecipeLocalization>
     */
    public function findLatestPublishedForInterfaceLocale(string $interfaceLocale, int $limit = 12): array;

    /** Returns the current published slug for an old slug, without redirect chains. */
    public function currentPublishedSlugForAlias(string $locale, string $slug): ?string;

    /** @return list<RecipeSitemapEntry> */
    public function findPublishedSitemapPage(string $locale, int $limit, int $offset): array;

    public function countPublished(string $locale): int;
}
