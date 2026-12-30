<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Exception\RecipeVersionConflict;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\Infrastructure\Persistence\Doctrine\Entity\RecipeIngredientRecord;
use App\Recipe\Infrastructure\Persistence\Doctrine\Entity\RecipeRecord;
use App\Recipe\Infrastructure\Persistence\Doctrine\Entity\RecipeStepRecord;
use App\Recipe\Infrastructure\Persistence\Doctrine\Entity\RecipeVersionRecord;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;

final class DoctrineRecipeRepository implements RecipeRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RecipeLocalizationRepository $localizations,
    ) {}

    public function save(Recipe $recipe): void
    {
        $this->entityManager->getConnection()->transactional(function () use ($recipe): void {
            $storedVersions = $this->lockStoredVersions($recipe->id());
            $desiredVersions = array_map(static fn(RecipeVersion $version): int => $version->versionNumber(), $recipe->versions());
            if (null !== $storedVersions && [] !== array_diff($storedVersions, $desiredVersions)) {
                throw new RecipeVersionConflict($storedVersions[count($storedVersions) - 1] ?? 0);
            }

            /** @var RecipeRecord|null $record */
            $record = $this->entityManager->find(RecipeRecord::class, $recipe->id()->value());

            if (null === $record) {
                $this->ensureUniqueRootSlug($recipe);
                $record = new RecipeRecord(
                    $recipe->id()->value(),
                    $recipe->slug()->value(),
                    $recipe->authorId(),
                    $recipe->coverMediaId(),
                );
                $this->entityManager->persist($record);
            } else {
                $record->changeSlug($recipe->slug()->value());
            }

            foreach ($recipe->versions() as $version) {
                $this->syncVersion($record, $version);
            }

            $this->entityManager->flush();

            foreach ($recipe->versions() as $version) {
                $this->syncSpanishLocalization(RecipeLocalization::fromSpanishVersion($recipe, $version));
            }
        });
    }

    private function ensureUniqueRootSlug(Recipe $recipe): void
    {
        $candidate = $recipe->slug()->value();
        $this->lockSlug($candidate);

        if (!$this->slugExists($candidate)) {
            return;
        }

        $versions = $recipe->versions();
        $initialVersion = $versions[0] ?? null;
        if (null === $initialVersion) {
            throw new RecipeSlugConflict('A recipe needs a version before its slug can be reserved.');
        }

        $base = (new AsciiSlugger('es'))->slug($initialVersion->title())->lower()->toString();
        $base = trim(substr($base, 0, 180), '-');
        if ('' === $base) {
            $base = 'receta';
        }

        $compactId = str_replace('-', '', $recipe->id()->value());
        foreach ([8, 12, 16, 24, 32] as $suffixLength) {
            $suffix = substr($compactId, -$suffixLength);
            $prefix = trim(substr($base, 0, 180 - $suffixLength - 1), '-');
            $candidate = ('' === $prefix ? 'receta' : $prefix) . '-' . $suffix;
            $this->lockSlug($candidate);

            if (!$this->slugExists($candidate)) {
                $recipe->changeSlug(Slug::fromString($candidate));

                return;
            }
        }

        throw new RecipeSlugConflict('A unique recipe slug could not be reserved.');
    }

    private function lockSlug(string $slug): void
    {
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))',
            ['lock_key' => 'recipe-slug:es:' . $slug],
        );
    }

    /** @return list<int>|null Null means the recipe does not exist. */
    private function lockStoredVersions(RecipeId $id): ?array
    {
        $connection = $this->entityManager->getConnection();
        if (false === $connection->fetchOne('SELECT id FROM recipe WHERE id = :id FOR UPDATE', ['id' => $id->value()])) {
            return null;
        }

        return array_map(
            static fn(array $row): int => ReadRow::integer($row, 'version_number', 1),
            $connection->fetchAllAssociative('SELECT version_number FROM recipe_version WHERE recipe_id = :id ORDER BY version_number', ['id' => $id->value()]),
        );
    }

    public function saveNewVersion(Recipe $recipe, int $expectedLatestVersion, ?string $publishLocale = null): void
    {
        $this->entityManager->getConnection()->transactional(function () use ($recipe, $expectedLatestVersion, $publishLocale): void {
            // Serialize version writes even when concurrent requests read before either commits.
            $storedVersions = $this->lockStoredVersions($recipe->id());
            $storedLatestVersion = null === $storedVersions ? 0 : ($storedVersions[count($storedVersions) - 1] ?? 0);
            if ($storedLatestVersion !== $expectedLatestVersion) {
                throw new RecipeVersionConflict($storedLatestVersion);
            }

            $versions = $recipe->versions();
            $newestVersion = $versions[count($versions) - 1] ?? null;
            if (null === $newestVersion || $newestVersion->versionNumber() !== $expectedLatestVersion + 1) {
                throw new RecipeVersionConflict($storedLatestVersion);
            }

            $this->save($recipe);
            if (null !== $publishLocale) {
                // Persist the draft first, but keep the outer transaction open through publication.
                $recipe->publishVersion($newestVersion->versionNumber());
                $this->publish($recipe, $newestVersion->versionNumber(), $publishLocale);
            }
        });
    }

    public function saveTranslation(Recipe $recipe, RecipeLocalization $translation, bool $publishImmediately = false): void
    {
        if ($recipe->id()->value() !== $translation->recipeId()->value()) {
            throw new \InvalidArgumentException('Translation belongs to another recipe.');
        }

        $this->entityManager->getConnection()->transactional(function () use ($recipe, $translation, $publishImmediately): void {
            $storedVersions = $this->lockStoredVersions($recipe->id());
            $storedLatest = null === $storedVersions ? 0 : ($storedVersions[count($storedVersions) - 1] ?? 0);
            if ($storedLatest !== $translation->versionNumber()) {
                throw new RecipeVersionConflict($storedLatest);
            }
            if (false === $this->entityManager->getConnection()->fetchOne('SELECT id FROM recipe WHERE id = :id AND deleted_at IS NULL', ['id' => $recipe->id()->value()])) {
                throw new RecipeVersionConflict($storedLatest);
            }

            $this->localizations->save($translation);
            if ($publishImmediately) {
                $this->publish($recipe, $translation->versionNumber(), $translation->locale());
            }
        });
    }

    public function publish(Recipe $recipe, int $versionNumber, string $locale): void
    {
        $this->entityManager->getConnection()->transactional(function () use ($recipe, $versionNumber, $locale): void {
            $storedVersions = $this->lockStoredVersions($recipe->id());
            $storedLatest = null === $storedVersions ? 0 : ($storedVersions[count($storedVersions) - 1] ?? 0);
            if ((null !== $storedVersions && $storedLatest !== $versionNumber) || (null === $storedVersions && 1 !== $versionNumber)) {
                throw new RecipeVersionConflict($storedLatest);
            }
            $this->save($recipe);
            $this->localizations->publish($recipe->id(), $versionNumber, $locale);
        });
    }

    public function updateCoverMedia(RecipeId $id, string $authorId, ?string $mediaAssetId): bool
    {
        $connection = $this->entityManager->getConnection();

        return $connection->transactional(function () use ($connection, $id, $authorId, $mediaAssetId): bool {
            // Serialize with editorial writes and hold the referenced ready asset until commit.
            if (false === $connection->fetchOne(
                'SELECT id FROM recipe WHERE id = :id AND author_id = :author AND deleted_at IS NULL FOR UPDATE',
                ['id' => $id->value(), 'author' => $authorId],
            )) {
                return false;
            }
            if (null !== $mediaAssetId && false === $connection->fetchOne(
                "SELECT id FROM media_asset WHERE id = :asset AND uploader_id = :author AND status = 'ready' FOR SHARE",
                ['asset' => $mediaAssetId, 'author' => $authorId],
            )) {
                return false;
            }
            $connection->update('recipe', ['cover_media_id' => $mediaAssetId], ['id' => $id->value()]);
            $record = $this->entityManager->find(RecipeRecord::class, $id->value());
            if ($record instanceof RecipeRecord) {
                $this->entityManager->refresh($record);
            }

            return true;
        });
    }

    public function softDelete(RecipeId $id, string $authorId): bool
    {
        $affected = $this->entityManager->getConnection()->executeStatement(
            'UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id AND author_id = :author_id AND deleted_at IS NULL',
            ['id' => $id->value(), 'author_id' => $authorId],
        );

        return 1 === $affected;
    }

    public function findPublished(): array
    {
        /** @var list<RecipeRecord> $records */
        $records = $this->entityManager->getRepository(RecipeRecord::class)->findBy(['deletedAt' => null]);
        $recipes = [];

        foreach ($records as $record) {
            $recipe = $this->get(RecipeId::fromString($record->id()));
            if (null !== $recipe && null !== $recipe->publishedVersion()) {
                $recipes[] = $recipe;
            }
        }

        return $recipes;
    }

    public function findByAuthor(string $authorId): array
    {
        /** @var list<RecipeRecord> $records */
        $records = $this->entityManager->getRepository(RecipeRecord::class)->findBy(['authorId' => $authorId, 'deletedAt' => null]);
        $recipes = [];

        foreach ($records as $record) {
            $recipe = $this->get(RecipeId::fromString($record->id()));
            if (null !== $recipe) {
                $recipes[] = $recipe;
            }
        }

        return $recipes;
    }

    public function slugExists(string $slug): bool
    {
        return 1 === (int) $this->entityManager->getConnection()->fetchOne(
            <<<'SQL'
            SELECT CASE
                WHEN EXISTS (SELECT 1 FROM recipe WHERE slug = :slug)
                  OR EXISTS (SELECT 1 FROM recipe_localized_slug WHERE locale = 'es' AND slug = :slug)
                THEN 1
                ELSE 0
            END
            SQL,
            ['slug' => $slug],
        );
    }

    public function findPublishedBySlug(string $slug): ?Recipe
    {
        /** @var RecipeRecord|null $record */
        $record = $this->entityManager->getRepository(RecipeRecord::class)->findOneBy(['slug' => $slug]);

        if (null === $record || null !== $record->deletedAt()) {
            return null;
        }

        foreach ($record->versions() as $version) {
            if (RecipeStatus::Published->value === $version->status()) {
                return $this->get(RecipeId::fromString($record->id()));
            }
        }

        return null;
    }

    public function findPublishedSlugs(int $limit = 50000, int $offset = 0): array
    {
        $limit = max(1, min($limit, 50000));
        $offset = max(0, $offset);

        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT r.slug
             FROM recipe r
             INNER JOIN recipe_version v ON v.recipe_id = r.id
             WHERE v.status = :status
               AND r.deleted_at IS NULL
             ORDER BY r.slug ASC
             LIMIT :limit OFFSET :offset',
            [
                'status' => RecipeStatus::Published->value,
                'limit' => $limit,
                'offset' => $offset,
            ],
            [
                'limit' => ParameterType::INTEGER,
                'offset' => ParameterType::INTEGER,
            ],
        );

        return array_map(static fn(mixed $slug): string => (string) $slug, $rows);
    }

    public function get(RecipeId $id): ?Recipe
    {
        /** @var RecipeRecord|null $record */
        $record = $this->entityManager->find(RecipeRecord::class, $id->value());

        if (null === $record || null !== $record->deletedAt()) {
            return null;
        }

        $versions = [];

        foreach ($record->versions() as $version) {
            $ingredients = [];
            foreach ($version->ingredients() as $ingredient) {
                $ingredients[] = new RecipeIngredient(
                    $ingredient->ingredientReference(),
                    $ingredient->quantity(),
                    $ingredient->unit(),
                    $ingredient->preparation(),
                    $ingredient->position(),
                    $ingredient->optional(),
                );
            }

            $steps = [];
            foreach ($version->steps() as $step) {
                $steps[] = new RecipeStep(
                    $step->position(),
                    $step->instruction(),
                    $step->durationSeconds(),
                    $step->temperatureCelsius(),
                );
            }

            $versions[] = RecipeVersion::reconstitute(
                $version->versionNumber(),
                $version->title(),
                $version->description(),
                RecipeStatus::from($version->status()),
                $version->prepMinutes(),
                $version->cookMinutes(),
                $version->servings(),
                $version->difficulty(),
                $ingredients,
                $steps,
            );
        }

        return Recipe::reconstitute(
            RecipeId::fromString($record->id()),
            Slug::fromString($record->slug()),
            $record->authorId(),
            $versions,
            $record->coverMediaId(),
        );
    }


    private function syncSpanishLocalization(RecipeLocalization $localization): void
    {
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO recipe_localization (
                id, recipe_id, version_id, locale, slug, title, description,
                ingredient_text, step_text, is_published
            ) VALUES (
                :id,
                :recipe_id,
                (SELECT id FROM recipe_version WHERE recipe_id = :recipe_id AND version_number = :version_number),
                'es',
                :slug,
                :title,
                :description,
                CAST(:ingredient_text AS JSON),
                CAST(:step_text AS JSON),
                FALSE
            )
            ON CONFLICT (version_id, locale) DO NOTHING
        SQL, [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $localization->recipeId()->value(),
            'version_number' => $localization->versionNumber(),
            'slug' => $localization->slug()->value(),
            'title' => $localization->title(),
            'description' => $localization->description(),
            'ingredient_text' => json_encode($localization->ingredientText(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'step_text' => json_encode($localization->stepText(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO recipe_localized_slug (id, recipe_id, locale, slug, is_current, is_public, created_at)
            VALUES (:id, :recipe_id, 'es', :slug, FALSE, FALSE, CURRENT_TIMESTAMP)
            ON CONFLICT (locale, slug) DO NOTHING
        SQL, [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $localization->recipeId()->value(),
            'slug' => $localization->slug()->value(),
        ]);
    }

    private function syncVersion(RecipeRecord $recipeRecord, RecipeVersion $version): void
    {
        $record = $recipeRecord->findVersion($version->versionNumber());

        if (null === $record) {
            $record = new RecipeVersionRecord(
                Uuid::v7()->toRfc4122(),
                $version->versionNumber(),
                $version->status()->value,
                $version->title(),
                $version->description(),
                $version->prepMinutes(),
                $version->cookMinutes(),
                $version->servings(),
                $version->difficulty(),
            );
            $recipeRecord->addVersion($record);
        } else {
            $record->update(
                $version->status()->value,
                $version->title(),
                $version->description(),
                $version->prepMinutes(),
                $version->cookMinutes(),
                $version->servings(),
                $version->difficulty(),
            );
        }

        $desiredIngredients = [];
        foreach ($version->ingredients() as $ingredient) {
            $desiredIngredients[$ingredient->position()] = true;
            $existing = $record->findIngredient($ingredient->position());

            if (null === $existing) {
                $record->addIngredient(new RecipeIngredientRecord(
                    Uuid::v7()->toRfc4122(),
                    $ingredient->ingredientReference(),
                    $ingredient->quantity(),
                    $ingredient->unit(),
                    $ingredient->preparation(),
                    $ingredient->position(),
                    $ingredient->optional(),
                ));

                continue;
            }

            $existing->update(
                $ingredient->ingredientReference(),
                $ingredient->quantity(),
                $ingredient->unit(),
                $ingredient->preparation(),
                $ingredient->optional(),
            );
        }

        foreach ($record->ingredients() as $existing) {
            if (!isset($desiredIngredients[$existing->position()])) {
                $record->removeIngredient($existing);
            }
        }

        $desiredSteps = [];
        foreach ($version->steps() as $step) {
            $desiredSteps[$step->position()] = true;
            $existing = $record->findStep($step->position());

            if (null === $existing) {
                $record->addStep(new RecipeStepRecord(
                    Uuid::v7()->toRfc4122(),
                    $step->position(),
                    $step->instruction(),
                    $step->durationSeconds(),
                    $step->temperatureCelsius(),
                ));

                continue;
            }

            $existing->update(
                $step->instruction(),
                $step->durationSeconds(),
                $step->temperatureCelsius(),
            );
        }

        foreach ($record->steps() as $existing) {
            if (!isset($desiredSteps[$existing->position()])) {
                $record->removeStep($existing);
            }
        }
    }
}
