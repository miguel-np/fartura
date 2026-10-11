<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use InvalidArgumentException;
use Symfony\Component\String\Slugger\AsciiSlugger;

final readonly class RecipeSlugGenerator
{
    private const MAX_SLUG_LENGTH = 180;
    private const SUFFIX_LENGTHS = [8, 12, 16, 24, 32];

    public function __construct(
        private RecipeRepository $recipes,
        private RecipeLocalizationRepository $localizations,
    ) {}

    public function generate(string $title, string $locale, RecipeId $recipeId): Slug
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        $base = (new AsciiSlugger($locale))->slug(trim($title))->lower()->toString();
        $base = trim(substr($base, 0, self::MAX_SLUG_LENGTH), '-');
        if ('' === $base) {
            $base = 'es' === $locale ? 'receta' : 'receita';
        }

        if (!$this->isReserved($locale, $base)) {
            return Slug::fromString($base);
        }

        // Prefer a readable, stable identifier over sequential suffixes such as "-2".
        $compactId = str_replace('-', '', $recipeId->value());
        foreach (self::SUFFIX_LENGTHS as $suffixLength) {
            $suffix = substr($compactId, -$suffixLength);
            $prefix = trim(substr($base, 0, self::MAX_SLUG_LENGTH - $suffixLength - 1), '-');
            $candidate = ('' === $prefix ? ('es' === $locale ? 'receta' : 'receita') : $prefix) . '-' . $suffix;

            if (!$this->isReserved($locale, $candidate)) {
                return Slug::fromString($candidate);
            }
        }

        throw new RecipeSlugConflict('A unique recipe slug could not be generated.');
    }

    private function isReserved(string $locale, string $slug): bool
    {
        // The Spanish repository query covers both root slugs and historical localized slugs.
        return 'es' === $locale
            ? $this->recipes->slugExists($slug)
            : $this->localizations->slugIsInUse($locale, $slug);
    }
}
