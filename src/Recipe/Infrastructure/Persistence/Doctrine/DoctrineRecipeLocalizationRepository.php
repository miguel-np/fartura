<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeSitemapEntry;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineRecipeLocalizationRepository implements RecipeLocalizationRepository
{
    private const string PUBLIC_LOCALIZATION = 'SELECT l.*, v.version_number ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE;

    private Connection $connection;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->connection = $entityManager->getConnection();
    }

    public function save(RecipeLocalization $localization): void
    {
        $this->assertLocale($localization->locale());
        $this->connection->transactional(function () use ($localization): void {
            $slug = $localization->slug()->value();
            $this->lockSlug($localization->locale(), $slug);

            if ($this->slugReservedByAnotherRecipe($localization->recipeId(), $localization->locale(), $slug)) {
                $slug = $this->uniqueLocalizedSlug($localization->recipeId(), $localization->title(), $localization->locale());
            }

            $this->persistLocalization($localization, $slug);
        });
    }

    private function persistLocalization(RecipeLocalization $localization, string $slug): void
    {
        $versionId = $this->versionId($localization->recipeId(), $localization->versionNumber());
        $existingPublished = $this->connection->fetchOne(
            'SELECT is_published FROM recipe_localization WHERE version_id = :version_id AND locale = :locale',
            ['version_id' => $versionId, 'locale' => $localization->locale()],
        );
        if (false !== $existingPublished && ReadRow::boolean(['published' => $existingPublished], 'published')) {
            throw new InvalidArgumentException('A published translation must be edited in a new recipe version.');
        }

        $parameters = [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $localization->recipeId()->value(),
            'version_id' => $versionId,
            'locale' => $localization->locale(),
            'slug' => $slug,
            'title' => $localization->title(),
            'description' => $localization->description(),
            'ingredient_text' => json_encode($localization->ingredientText(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'step_text' => json_encode($localization->stepText(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];

        $written = $this->connection->executeStatement(<<<'SQL'
            INSERT INTO recipe_localization (
                id, recipe_id, version_id, locale, slug, title, description,
                ingredient_text, step_text, is_published
            ) VALUES (
                :id, :recipe_id, :version_id, :locale, :slug, :title, :description,
                CAST(:ingredient_text AS JSON), CAST(:step_text AS JSON), FALSE
            )
            ON CONFLICT (version_id, locale) DO UPDATE SET
                slug = EXCLUDED.slug,
                title = EXCLUDED.title,
                description = EXCLUDED.description,
                ingredient_text = EXCLUDED.ingredient_text,
                step_text = EXCLUDED.step_text,
                is_published = FALSE,
                published_at = NULL,
                modified_at = NULL
            WHERE recipe_localization.is_published = FALSE
        SQL, $parameters);
        if (1 !== $written) {
            // Publication may have committed while this draft edit was waiting on the row.
            throw new InvalidArgumentException('A published translation must be edited in a new recipe version.');
        }

        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO recipe_localized_slug (id, recipe_id, locale, slug, is_current, is_public, created_at)
            VALUES (:id, :recipe_id, :locale, :slug, FALSE, FALSE, CURRENT_TIMESTAMP)
            ON CONFLICT (locale, slug) DO NOTHING
        SQL, [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $localization->recipeId()->value(),
            'locale' => $localization->locale(),
            'slug' => $slug,
        ]);

        $reservedRecipeId = $this->connection->fetchOne(
            'SELECT recipe_id FROM recipe_localized_slug WHERE locale = :locale AND slug = :slug',
            ['locale' => $localization->locale(), 'slug' => $slug],
        );
        if (false === $reservedRecipeId || ReadRow::string(['owner' => $reservedRecipeId], 'owner') !== $localization->recipeId()->value()) {
            throw new RecipeSlugConflict('Recipe slug is already in use for this locale.');
        }
    }

    public function slugIsInUse(string $locale, string $slug): bool
    {
        $this->assertLocale($locale);

        return false !== $this->connection->fetchOne(<<<'SQL'
            SELECT 1
            WHERE EXISTS (
                SELECT 1 FROM recipe_localized_slug
                WHERE locale = :locale AND slug = :slug
            )
            OR (
                :locale = 'es'
                AND EXISTS (SELECT 1 FROM recipe WHERE slug = :slug)
            )
            LIMIT 1
        SQL, ['locale' => $locale, 'slug' => $slug]);
    }

    public function reservedSlugForRecipe(RecipeId $recipeId, string $locale): ?string
    {
        $this->assertLocale($locale);
        $slug = $this->connection->fetchOne(<<<'SQL'
            SELECT slug
            FROM recipe_localized_slug
            WHERE recipe_id = :recipe_id AND locale = :locale
            ORDER BY is_current DESC, is_public DESC, created_at DESC
            LIMIT 1
        SQL, ['recipe_id' => $recipeId->value(), 'locale' => $locale]);

        return false === $slug ? null : ReadRow::string(['slug' => $slug], 'slug');
    }

    private function lockSlug(string $locale, string $slug): void
    {
        $this->connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))',
            ['lock_key' => 'recipe-slug:' . $locale . ':' . $slug],
        );
    }

    private function slugReservedByAnotherRecipe(RecipeId $recipeId, string $locale, string $slug): bool
    {
        $owner = $this->connection->fetchOne(
            'SELECT recipe_id FROM recipe_localized_slug WHERE locale = :locale AND slug = :slug',
            ['locale' => $locale, 'slug' => $slug],
        );
        if (false !== $owner && ReadRow::string(['owner' => $owner], 'owner') !== $recipeId->value()) {
            return true;
        }

        if ('es' !== $locale) {
            return false;
        }

        $rootOwner = $this->connection->fetchOne(
            'SELECT id FROM recipe WHERE slug = :slug',
            ['slug' => $slug],
        );

        return false !== $rootOwner && ReadRow::string(['owner' => $rootOwner], 'owner') !== $recipeId->value();
    }

    private function uniqueLocalizedSlug(RecipeId $recipeId, string $title, string $locale): string
    {
        $base = (new AsciiSlugger($locale))->slug(trim($title))->lower()->toString();
        $base = trim(substr($base, 0, 180), '-');
        if ('' === $base) {
            $base = 'es' === $locale ? 'receta' : 'receita';
        }

        $compactId = str_replace('-', '', $recipeId->value());
        foreach ([8, 12, 16, 24, 32] as $suffixLength) {
            $suffix = substr($compactId, -$suffixLength);
            $prefix = trim(substr($base, 0, 180 - $suffixLength - 1), '-');
            $candidate = ('' === $prefix ? ('es' === $locale ? 'receta' : 'receita') : $prefix) . '-' . $suffix;
            $this->lockSlug($locale, $candidate);
            if (!$this->slugReservedByAnotherRecipe($recipeId, $locale, $candidate)) {
                return $candidate;
            }
        }

        throw new RecipeSlugConflict('Recipe slug is already in use for this locale.');
    }

    public function publish(RecipeId $recipeId, int $versionNumber, string $locale): void
    {
        $this->assertLocale($locale);
        $this->connection->beginTransaction();

        try {
            $localization = $this->connection->fetchAssociative(
                'SELECT slug FROM recipe_localization WHERE recipe_id = :recipe_id AND version_id = (
                    SELECT id FROM recipe_version WHERE recipe_id = :recipe_id AND version_number = :version_number
                ) AND locale = :locale',
                [
                    'recipe_id' => $recipeId->value(),
                    'version_number' => $versionNumber,
                    'locale' => $locale,
                ],
            );
            if (false === $localization) {
                throw new InvalidArgumentException('Recipe translation does not exist.');
            }

            $slug = ReadRow::string($localization, 'slug');
            $collision = $this->connection->fetchOne(
                'SELECT recipe_id FROM recipe_localized_slug WHERE locale = :locale AND slug = :slug',
                ['locale' => $locale, 'slug' => $slug],
            );
            if (false !== $collision && $collision !== $recipeId->value()) {
                throw new InvalidArgumentException('Recipe slug is already in use for this locale.');
            }

            $this->connection->executeStatement(
                'UPDATE recipe_localized_slug SET is_current = FALSE WHERE recipe_id = :recipe_id AND locale = :locale AND is_current = TRUE AND slug <> :slug',
                ['recipe_id' => $recipeId->value(), 'locale' => $locale, 'slug' => $slug],
            );

            $current = $this->connection->fetchOne(
                'SELECT id FROM recipe_localized_slug WHERE recipe_id = :recipe_id AND locale = :locale AND slug = :slug',
                ['recipe_id' => $recipeId->value(), 'locale' => $locale, 'slug' => $slug],
            );
            if (false === $current) {
                $this->connection->insert('recipe_localized_slug', [
                    'id' => Uuid::v7()->toRfc4122(),
                    'recipe_id' => $recipeId->value(),
                    'locale' => $locale,
                    'slug' => $slug,
                    'is_current' => true,
                    'is_public' => true,
                    'created_at' => $this->connection->convertToDatabaseValue(new DateTimeImmutable(), 'datetime_immutable'),
                ]);
            } else {
                $this->connection->executeStatement(
                    'UPDATE recipe_localized_slug SET is_current = TRUE, is_public = TRUE WHERE id = :id',
                    ['id' => $current],
                );
            }

            $this->connection->executeStatement(
                'UPDATE recipe_localization
                 SET is_published = TRUE,
                     published_at = COALESCE(published_at, CURRENT_TIMESTAMP),
                     modified_at = CURRENT_TIMESTAMP
                 WHERE recipe_id = :recipe_id AND version_id = (
                    SELECT id FROM recipe_version WHERE recipe_id = :recipe_id AND version_number = :version_number
                 ) AND locale = :locale',
                [
                    'recipe_id' => $recipeId->value(),
                    'version_number' => $versionNumber,
                    'locale' => $locale,
                ],
            );

            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }
    }

    public function findPublishedBySlug(string $locale, string $slug): ?RecipeLocalization
    {
        $this->assertLocale($locale);
        $row = $this->connection->fetchAssociative(
            self::PUBLIC_LOCALIZATION . ' AND s.locale = :locale AND s.slug = :slug LIMIT 1',
            ['locale' => $locale, 'slug' => $slug],
        );

        return false === $row ? null : RecipeLocalizationReadMapper::map($row);
    }

    public function findPublishedBySlugForAccess(string $interfaceLocale, string $slug, ?string $contentLocale = null): ?RecipeLocalization
    {
        $this->assertLocale($interfaceLocale);

        if (null !== $contentLocale) {
            return $this->findPublishedBySlug($contentLocale, $slug);
        }

        $relation = PublicRecipeReadRelation::FROM;
        $visible = PublicRecipeReadRelation::VISIBLE;
        // A hidden preferred slug must not redirect to a different recipe that shares it.
        $row = $this->connection->fetchAssociative(
            <<<SQL
            SELECT l.*, v.version_number, CASE WHEN $visible THEN 1 ELSE 0 END AS access_allowed
            $relation
            WHERE r.deleted_at IS NULL AND s.slug = :slug
            ORDER BY CASE WHEN l.locale = :locale THEN 0 ELSE 1 END, l.locale ASC
            LIMIT 1
            SQL,
            ['slug' => $slug, 'locale' => $interfaceLocale],
        );

        return false === $row || 1 !== ReadRow::integer($row, 'access_allowed') ? null : RecipeLocalizationReadMapper::map($row);
    }

    public function findForVersionAndLocale(RecipeId $recipeId, int $versionNumber, string $locale): ?RecipeLocalization
    {
        $this->assertLocale($locale);
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT l.*, v.version_number
            FROM recipe_localization l
            INNER JOIN recipe_version v ON v.id = l.version_id AND v.recipe_id = l.recipe_id
            WHERE l.recipe_id = :recipe_id
              AND v.version_number = :version_number
              AND l.locale = :locale
            LIMIT 1
        SQL, ['recipe_id' => $recipeId->value(), 'version_number' => $versionNumber, 'locale' => $locale]);

        return false === $row ? null : RecipeLocalizationReadMapper::map($row);
    }

    public function findPublishedTranslationsForRecipe(RecipeId $recipeId, int $versionNumber): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::PUBLIC_LOCALIZATION . ' AND r.id = :recipe_id AND v.version_number = :version_number ORDER BY l.locale ASC',
            ['recipe_id' => $recipeId->value(), 'version_number' => $versionNumber],
        );

        $translations = [];
        foreach ($rows as $row) {
            $translation = RecipeLocalizationReadMapper::map($row);
            $translations[$translation->locale()] = $translation;
        }

        return $translations;
    }

    public function findLatestPublished(string $locale, int $limit = 12): array
    {
        $this->assertLocale($locale);
        $rows = $this->connection->fetchAllAssociative(
            self::PUBLIC_LOCALIZATION . ' AND s.locale = :locale ORDER BY l.published_at DESC NULLS LAST, l.title ASC, r.id ASC LIMIT :limit',
            ['locale' => $locale, 'limit' => max(1, min($limit, 50))],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(RecipeLocalizationReadMapper::map(...), $rows);
    }

    public function findLatestPublishedForInterfaceLocale(string $interfaceLocale, int $limit = 12): array
    {
        $this->assertLocale($interfaceLocale);
        $relation = PublicRecipeReadRelation::FROM;
        $visible = PublicRecipeReadRelation::VISIBLE;
        $rank = PublicRecipeReadRelation::PREFERRED_LOCALE_RANK;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            WITH ranked AS (
                SELECT l.*, v.version_number, $rank
                $relation WHERE $visible
            )
            SELECT * FROM ranked
            WHERE locale_rank = 1
            ORDER BY published_at DESC NULLS LAST, title ASC, recipe_id ASC
            LIMIT :limit
            SQL,
            ['locale' => $interfaceLocale, 'limit' => max(1, min($limit, 50))],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(RecipeLocalizationReadMapper::map(...), $rows);
    }

    public function currentPublishedSlugForAlias(string $locale, string $slug): ?string
    {
        $this->assertLocale($locale);
        $relation = PublicRecipeReadRelation::FROM;
        $visible = PublicRecipeReadRelation::VISIBLE;
        $current = $this->connection->fetchOne(
            <<<SQL
            SELECT s.slug
            $relation
            INNER JOIN recipe_localized_slug old_slug
                ON old_slug.recipe_id = r.id AND old_slug.locale = s.locale
               AND old_slug.is_current = FALSE AND old_slug.is_public = TRUE
            WHERE $visible AND old_slug.locale = :locale AND old_slug.slug = :slug
            LIMIT 1
            SQL,
            ['locale' => $locale, 'slug' => $slug],
        );

        return false === $current ? null : ReadRow::string(['slug' => $current], 'slug');
    }

    public function findPublishedSitemapPage(string $locale, int $limit, int $offset): array
    {
        $this->assertLocale($locale);
        $relation = PublicRecipeReadRelation::FROM;
        $visible = PublicRecipeReadRelation::VISIBLE;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT s.recipe_id, v.version_number, s.locale, s.slug, l.modified_at
            $relation
            WHERE $visible AND s.locale = :locale
            ORDER BY s.slug ASC
            LIMIT :limit OFFSET :offset
            SQL,
            ['locale' => $locale, 'limit' => max(1, min($limit, 50000)), 'offset' => max(0, $offset)],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return array_map(
            static function (array $row): RecipeSitemapEntry {
                $modifiedAt = ReadRow::nullableString($row, 'modified_at');

                return new RecipeSitemapEntry(
                    ReadRow::string($row, 'recipe_id'),
                    ReadRow::integer($row, 'version_number', 1),
                    ReadRow::string($row, 'locale'),
                    ReadRow::string($row, 'slug'),
                    null === $modifiedAt ? null : new DateTimeImmutable($modifiedAt),
                );
            },
            $rows,
        );
    }

    public function countPublished(string $locale): int
    {
        $this->assertLocale($locale);
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(DISTINCT s.slug) AS count ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE . ' AND s.locale = :locale',
            ['locale' => $locale],
        );
        if (false === $row) {
            throw new \UnexpectedValueException('Missing sitemap recipe count.');
        }

        return ReadRow::integer($row, 'count', 0);
    }

    private function versionId(RecipeId $recipeId, int $versionNumber): string
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM recipe_version WHERE recipe_id = :recipe_id AND version_number = :version_number',
            ['recipe_id' => $recipeId->value(), 'version_number' => $versionNumber],
        );
        if (false === $id) {
            throw new InvalidArgumentException('Recipe version does not exist.');
        }

        return ReadRow::string(['id' => $id], 'id');
    }

    private function assertLocale(string $locale): void
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }
    }
}
