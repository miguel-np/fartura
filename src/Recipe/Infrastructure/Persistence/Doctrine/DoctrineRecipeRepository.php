<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\RecipeSlugGenerator;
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
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class DoctrineRecipeRepository implements RecipeRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RecipeLocalizationRepository $localizations,
        private readonly RecipeSlugGenerator $slugGenerator,
    ) {}

    public function save(Recipe $recipe): void
    {
        /** @var RecipeRecord|null $record */
        $record = $this->entityManager->find(RecipeRecord::class, $recipe->id()->value());

        if (null === $record) {
            $this->entityManager->getConnection()->transactional(function () use ($recipe): void {
                $connection = $this->entityManager->getConnection();
                $lockKey = 'recipe-slug:es:' . $recipe->slug()->value();
                $connection->executeQuery(
                    'SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))',
                    ['lock_key' => $lockKey],
                );

                if ($this->localizations->slugIsInUse('es', $recipe->slug()->value())) {
                    $initialVersion = $recipe->versions()[0] ?? null;
                    if (null === $initialVersion) {
                        throw new \InvalidArgumentException('A recipe needs a version before it can be saved.');
                    }

                    $recipe->changeSlug($this->slugGenerator->generate($initialVersion->title(), 'es', $recipe->id()));
                    $connection->executeQuery(
                        'SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))',
                        ['lock_key' => 'recipe-slug:es:' . $recipe->slug()->value()],
                    );

                    if ($this->localizations->slugIsInUse('es', $recipe->slug()->value())) {
                        throw new \InvalidArgumentException('A unique recipe slug could not be reserved.');
                    }
                }

                $record = new RecipeRecord(
                    $recipe->id()->value(),
                    $recipe->slug()->value(),
                    $recipe->authorId(),
                    $recipe->coverMediaId(),
                );
                $this->entityManager->persist($record);
                $this->persistRecipeState($recipe, $record);
            });

            return;
        }

        $this->entityManager->getConnection()->transactional(function () use ($recipe, $record): void {
            $record->changeSlug($recipe->slug()->value());
            $record->changeCoverMedia($recipe->coverMediaId());
            $this->persistRecipeState($recipe, $record);
        });
    }

    private function persistRecipeState(Recipe $recipe, RecipeRecord $record): void
    {
        $desiredVersions = [];

        foreach ($recipe->versions() as $version) {
            $desiredVersions[$version->versionNumber()] = true;
            $this->syncVersion($record, $version);
        }

        foreach ($record->versions() as $existing) {
            if (!isset($desiredVersions[$existing->versionNumber()])) {
                $record->removeVersion($existing);
            }
        }

        $this->entityManager->flush();

        foreach ($recipe->versions() as $version) {
            $this->syncSpanishLocalization(RecipeLocalization::fromSpanishVersion($recipe, $version));
        }
    }

    public function saveNewVersion(Recipe $recipe, int $expectedLatestVersion): void
    {
        $connection = $this->entityManager->getConnection();

        $connection->transactional(function () use ($connection, $recipe, $expectedLatestVersion): void {
            // Serialize editorial writes even when both requests read the aggregate before either commits.
            $lockedId = $connection->fetchOne(
                'SELECT id FROM recipe WHERE id = :id FOR UPDATE',
                ['id' => $recipe->id()->value()],
            );

            $storedLatestVersion = false === $lockedId
                ? 0
                : (int) $connection->fetchOne(
                    'SELECT COALESCE(MAX(version_number), 0) FROM recipe_version WHERE recipe_id = :id',
                    ['id' => $recipe->id()->value()],
                );

            if ($storedLatestVersion !== $expectedLatestVersion) {
                throw new RecipeVersionConflict($storedLatestVersion);
            }

            $versions = $recipe->versions();
            $newestVersion = $versions[count($versions) - 1] ?? null;
            if (null === $newestVersion || $newestVersion->versionNumber() !== $expectedLatestVersion + 1) {
                throw new RecipeVersionConflict($storedLatestVersion);
            }

            $this->save($recipe);
        });
    }

    public function publish(Recipe $recipe, int $versionNumber, string $locale): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->transactional(function () use ($recipe, $versionNumber, $locale): void {
            $this->save($recipe);
            $this->localizations->publish($recipe->id(), $versionNumber, $locale);
        });
    }

    public function findPublished(): array
    {
        /** @var list<RecipeRecord> $records */
        $records = $this->entityManager->getRepository(RecipeRecord::class)->findAll();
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
        $records = $this->entityManager->getRepository(RecipeRecord::class)->findBy(['authorId' => $authorId]);
        $recipes = [];

        foreach ($records as $record) {
            $recipe = $this->get(RecipeId::fromString($record->id()));
            if (null !== $recipe) {
                $recipes[] = $recipe;
            }
        }

        return $recipes;
    }

    public function findPublishedBySlug(string $slug): ?Recipe
    {
        /** @var RecipeRecord|null $record */
        $record = $this->entityManager->getRepository(RecipeRecord::class)->findOneBy(['slug' => $slug]);

        if (null === $record) {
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

        if (null === $record) {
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
