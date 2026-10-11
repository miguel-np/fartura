<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeSitemapEntry;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineRecipeLocalizationRepository implements RecipeLocalizationRepository
{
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
        if (true === $existingPublished || 1 === $existingPublished || 't' === $existingPublished || '1' === $existingPublished) {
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

        $this->connection->executeStatement(<<<'SQL'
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
        SQL, $parameters);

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
        if (false === $reservedRecipeId || (string) $reservedRecipeId !== $localization->recipeId()->value()) {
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

        return false === $slug ? null : (string) $slug;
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
        if (false !== $owner && (string) $owner !== $recipeId->value()) {
            return true;
        }

        if ('es' !== $locale) {
            return false;
        }

        $rootOwner = $this->connection->fetchOne(
            'SELECT id FROM recipe WHERE slug = :slug',
            ['slug' => $slug],
        );

        return false !== $rootOwner && (string) $rootOwner !== $recipeId->value();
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

            $slug = (string) $localization['slug'];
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
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT l.*
            FROM recipe_localized_slug s
            INNER JOIN recipe r ON r.id = s.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_localization l
                ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
            INNER JOIN recipe_version v
                ON v.id = l.version_id AND v.status = 'published'
            WHERE s.locale = :locale
              AND s.slug = :slug
              AND s.is_current = TRUE
              AND s.is_public = TRUE
              AND l.is_published = TRUE
            ORDER BY v.version_number DESC
            LIMIT 1
        SQL, ['locale' => $locale, 'slug' => $slug]);

        return false === $row ? null : $this->fromRow($row);
    }

    public function findPublishedBySlugForAccess(string $interfaceLocale, string $slug, ?string $contentLocale = null): ?RecipeLocalization
    {
        $this->assertLocale($interfaceLocale);

        if (null !== $contentLocale) {
            $this->assertLocale($contentLocale);

            return $this->findPublishedBySlug($contentLocale, $slug);
        }

        $preferred = $this->findPublishedBySlug($interfaceLocale, $slug);
        if (null !== $preferred) {
            return $preferred;
        }

        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT l.*
            FROM recipe_localized_slug s
            INNER JOIN recipe r ON r.id = s.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_localization l
                ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
            INNER JOIN recipe_version v
                ON v.id = l.version_id AND v.status = 'published'
            WHERE s.slug = :slug
              AND s.locale <> :interface_locale
              AND s.is_current = TRUE
              AND s.is_public = TRUE
              AND l.is_published = TRUE
            ORDER BY s.locale ASC
            LIMIT 1
        SQL, ['slug' => $slug, 'interface_locale' => $interfaceLocale]);

        return false === $row ? null : $this->fromRow($row);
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

        return false === $slug ? null : (string) $slug;
    }

    public function findForVersionAndLocale(RecipeId $recipeId, int $versionNumber, string $locale): ?RecipeLocalization
    {
        $this->assertLocale($locale);
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT l.*
            FROM recipe_localization l
            INNER JOIN recipe_version v ON v.id = l.version_id
            WHERE l.recipe_id = :recipe_id
              AND v.version_number = :version_number
              AND l.locale = :locale
            LIMIT 1
        SQL, ['recipe_id' => $recipeId->value(), 'version_number' => $versionNumber, 'locale' => $locale]);

        return false === $row ? null : $this->fromRow($row);
    }

    public function findPublishedTranslationsForRecipe(RecipeId $recipeId, int $versionNumber): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT l.*
            FROM recipe_localization l
            INNER JOIN recipe r ON r.id = l.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_version v ON v.id = l.version_id AND v.status = 'published'
            WHERE l.recipe_id = :recipe_id
              AND v.version_number = :version_number
              AND l.is_published = TRUE
            ORDER BY l.locale ASC
        SQL, ['recipe_id' => $recipeId->value(), 'version_number' => $versionNumber]);

        $translations = [];
        foreach ($rows as $row) {
            $translation = $this->fromRow($row);
            $translations[$translation->locale()] = $translation;
        }

        return $translations;
    }

    public function findLatestPublished(string $locale, int $limit = 12): array
    {
        $this->assertLocale($locale);
        $limit = max(1, min($limit, 50));
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT l.*
            FROM recipe_localized_slug s
            INNER JOIN recipe r ON r.id = s.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_localization l
                ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
            INNER JOIN recipe_version v
                ON v.id = l.version_id AND v.status = 'published'
            WHERE s.locale = :locale
              AND s.is_current = TRUE
              AND s.is_public = TRUE
              AND l.is_published = TRUE
            ORDER BY l.published_at DESC NULLS LAST, l.title ASC
            LIMIT :limit
        SQL, ['locale' => $locale, 'limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return array_map(fn(array $row): RecipeLocalization => $this->fromRow($row), $rows);
    }

    public function findLatestPublishedForInterfaceLocale(string $interfaceLocale, int $limit = 12): array
    {
        $this->assertLocale($interfaceLocale);
        $limit = max(1, min($limit, 50));

        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            WITH ranked AS (
                SELECT
                    l.*,
                    ROW_NUMBER() OVER (
                        PARTITION BY l.recipe_id
                        ORDER BY
                            CASE WHEN l.locale = :interface_locale THEN 0 ELSE 1 END,
                            l.locale ASC
                    ) AS row_number
                FROM recipe_localized_slug s
                INNER JOIN recipe r ON r.id = s.recipe_id AND r.deleted_at IS NULL
                INNER JOIN recipe_localization l
                    ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
                INNER JOIN recipe_version v
                    ON v.id = l.version_id AND v.status = 'published'
                WHERE s.is_current = TRUE
                  AND s.is_public = TRUE
                  AND l.is_published = TRUE
            )
            SELECT *
            FROM ranked
            WHERE row_number = 1
            ORDER BY published_at DESC NULLS LAST, title ASC
            LIMIT :limit
        SQL, [
            'interface_locale' => $interfaceLocale,
            'limit' => $limit,
        ], [
            'limit' => ParameterType::INTEGER,
        ]);

        return array_map(fn(array $row): RecipeLocalization => $this->fromRow($row), $rows);
    }

    public function currentPublishedSlugForAlias(string $locale, string $slug): ?string
    {
        $this->assertLocale($locale);
        $current = $this->connection->fetchOne(<<<'SQL'
            SELECT current_slug.slug
            FROM recipe_localized_slug old_slug
            INNER JOIN recipe r ON r.id = old_slug.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_localized_slug current_slug
                ON current_slug.recipe_id = old_slug.recipe_id
               AND current_slug.locale = old_slug.locale
               AND current_slug.is_current = TRUE
            INNER JOIN recipe_localization l
                ON l.recipe_id = current_slug.recipe_id
               AND l.locale = current_slug.locale
               AND l.slug = current_slug.slug
               AND l.is_published = TRUE
            INNER JOIN recipe_version v
                ON v.id = l.version_id
               AND v.status = 'published'
            WHERE old_slug.locale = :locale
              AND old_slug.slug = :slug
              AND old_slug.is_current = FALSE
              AND old_slug.is_public = TRUE
            ORDER BY v.version_number DESC
            LIMIT 1
        SQL, ['locale' => $locale, 'slug' => $slug]);

        return false === $current ? null : (string) $current;
    }

    public function findPublishedSitemapPage(string $locale, int $limit, int $offset): array
    {
        $this->assertLocale($locale);
        $limit = max(1, min($limit, 50000));
        $offset = max(0, $offset);
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT s.recipe_id, v.version_number, s.locale, s.slug, l.modified_at
            FROM recipe_localized_slug s
            INNER JOIN recipe r ON r.id = s.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_localization l
                ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
            INNER JOIN recipe_version v
                ON v.id = l.version_id AND v.status = 'published'
            WHERE s.locale = :locale
              AND s.is_current = TRUE
              AND s.is_public = TRUE
              AND l.is_published = TRUE
              AND NOT EXISTS (
                  SELECT 1
                  FROM content_moderation cm
                  WHERE cm.target_type = 'recipe'
                    AND cm.target_id = s.recipe_id
                    AND cm.visibility = 'hidden'
              )
            ORDER BY s.slug ASC
            LIMIT :limit OFFSET :offset
        SQL, ['locale' => $locale, 'limit' => $limit, 'offset' => $offset], [
            'limit' => ParameterType::INTEGER,
            'offset' => ParameterType::INTEGER,
        ]);

        return array_map(
            static fn(array $row): RecipeSitemapEntry => new RecipeSitemapEntry(
                (string) $row['recipe_id'],
                (int) $row['version_number'],
                (string) $row['locale'],
                (string) $row['slug'],
                null === $row['modified_at'] ? null : new DateTimeImmutable((string) $row['modified_at']),
            ),
            $rows,
        );
    }

    public function countPublished(string $locale): int
    {
        $this->assertLocale($locale);
        return (int) $this->connection->fetchOne(<<<'SQL'
            SELECT COUNT(DISTINCT s.slug)
            FROM recipe_localized_slug s
            INNER JOIN recipe r ON r.id = s.recipe_id AND r.deleted_at IS NULL
            INNER JOIN recipe_localization l
                ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
            INNER JOIN recipe_version v
                ON v.id = l.version_id AND v.status = 'published'
            WHERE s.locale = :locale
              AND s.is_current = TRUE
              AND s.is_public = TRUE
              AND l.is_published = TRUE
              AND NOT EXISTS (
                  SELECT 1
                  FROM content_moderation cm
                  WHERE cm.target_type = 'recipe'
                    AND cm.target_id = s.recipe_id
                    AND cm.visibility = 'hidden'
              )
        SQL, ['locale' => $locale]);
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

        return (string) $id;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function fromRow(array $row): RecipeLocalization
    {
        $ingredientText = json_decode((string) $row['ingredient_text'], true, flags: JSON_THROW_ON_ERROR);
        $stepText = json_decode((string) $row['step_text'], true, flags: JSON_THROW_ON_ERROR);

        return new RecipeLocalization(
            RecipeId::fromString((string) $row['recipe_id']),
            (int) $this->connection->fetchOne(
                'SELECT version_number FROM recipe_version WHERE id = :id',
                ['id' => $row['version_id']],
            ),
            (string) $row['locale'],
            Slug::fromString((string) $row['slug']),
            (string) $row['title'],
            null === $row['description'] ? null : (string) $row['description'],
            $ingredientText,
            $stepText,
            (bool) $row['is_published'],
            null === $row['published_at'] ? null : new DateTimeImmutable((string) $row['published_at']),
            null === $row['modified_at'] ? null : new DateTimeImmutable((string) $row['modified_at']),
        );
    }

    private function assertLocale(string $locale): void
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }
    }
}
