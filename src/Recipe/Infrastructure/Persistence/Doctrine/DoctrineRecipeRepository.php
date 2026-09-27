<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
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
    ) {}

    public function save(Recipe $recipe): void
    {
        /** @var RecipeRecord|null $record */
        $record = $this->entityManager->find(RecipeRecord::class, $recipe->id()->value());

        if (null === $record) {
            $record = new RecipeRecord(
                $recipe->id()->value(),
                $recipe->slug()->value(),
                $recipe->authorId(),
            );
            $this->entityManager->persist($record);
        } else {
            $record->changeSlug($recipe->slug()->value());
        }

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
        );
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
