<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use InvalidArgumentException;
use Symfony\Component\String\Slugger\AsciiSlugger;

final readonly class RecipeSlugGenerator
{
    private const MAX_SLUG_LENGTH = 180;

    public function __construct(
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

        if (!$this->localizations->slugIsInUse($locale, $base)) {
            return Slug::fromString($base);
        }

        // A stable UUID suffix is more readable than a sequential "-2" suffix and
        // avoids exposing creation order. The database remains the uniqueness authority.
        $compactId = str_replace('-', '', $recipeId->value());
        foreach ([8, 12, 16, 24, 32] as $suffixLength) {
            $suffix = substr($compactId, -$suffixLength);
            $prefix = trim(substr($base, 0, self::MAX_SLUG_LENGTH - $suffixLength - 1), '-');
            $candidate = ('' === $prefix ? ('es' === $locale ? 'receta' : 'receita') : $prefix) . '-' . $suffix;

            if (!$this->localizations->slugIsInUse($locale, $candidate)) {
                return Slug::fromString($candidate);
            }
        }

        throw new InvalidArgumentException('A unique recipe slug could not be generated.');
    }
}
