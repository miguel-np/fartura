<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DoctrineRecipeRepositoryTest extends KernelTestCase
{
    public function testRecipeIsPersistedAndReconstitutedWithStructuredContent(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'editor-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        ));
        $entityManager->flush();

        $repository = self::getContainer()->get(RecipeRepository::class);

        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = Slug::fromString('tortilla-' . substr(str_replace('-', '', $id->value()), 0, 10));

        $version = RecipeVersion::draft(
            1,
            'Tortilla de patata',
            'Receta tradicional.',
            10,
            20,
            4,
            'easy',
        );
        $version->addIngredient(new RecipeIngredient('potato', '500', 'g', 'peladas', 1, false));
        $version->addIngredient(new RecipeIngredient('egg', '4', 'unit', null, 2, false));
        $version->addStep(new RecipeStep(1, 'Cocer las patatas.', 600));
        $version->addStep(new RecipeStep(2, 'Mezclar con huevo.', null, 180));

        $recipe = Recipe::create($id, $slug, $userId, $version);
        $repository->save($recipe);

        $entityManager->clear();

        $loaded = $repository->get($id);

        self::assertNotNull($loaded);
        self::assertSame($slug->value(), $loaded->slug()->value());
        self::assertSame($userId, $loaded->authorId());
        self::assertCount(1, $loaded->versions());
        self::assertSame('Tortilla de patata', $loaded->versions()[0]->title());
        self::assertCount(2, $loaded->versions()[0]->ingredients());
        self::assertSame('500.000', $loaded->versions()[0]->ingredients()[0]->quantity());
        self::assertSame('Cocer las patatas.', $loaded->versions()[0]->steps()[0]->instruction());
    }

    public function testDuplicateRecipeTitlesReceiveStableUniqueSlugsInsteadOfNumericSuffixes(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'slug-collision-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $repository = self::getContainer()->get(RecipeRepository::class);
        $firstId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $secondId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $first = Recipe::create($firstId, Slug::fromString('tarta-de-manzana'), $userId, RecipeVersion::draft(1, 'Tarta de manzana'));
        $second = Recipe::create($secondId, Slug::fromString('tarta-de-manzana'), $userId, RecipeVersion::draft(1, 'Tarta de manzana'));

        $repository->save($first);
        $repository->save($second);

        $expectedSecondSlug = 'tarta-de-manzana-' . substr(str_replace('-', '', $secondId->value()), -8);
        self::assertSame('tarta-de-manzana', $first->slug()->value());
        self::assertSame($expectedSecondSlug, $second->slug()->value());
        self::assertSame($expectedSecondSlug, $repository->get($secondId)?->slug()->value());
        self::assertSame(2, (int) $entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM recipe WHERE slug LIKE :slug_prefix',
            ['slug_prefix' => 'tarta-de-manzana%'],
        ));
    }

    public function testConcurrentEditorialSaveCannotOverwriteANewerVersion(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'race-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        ));
        $entityManager->flush();

        $repository = self::getContainer()->get(RecipeRepository::class);
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = Slug::fromString('race-' . substr(str_replace('-', '', $id->value()), 0, 10));
        $recipe = Recipe::create(
            $id,
            $slug,
            $userId,
            RecipeVersion::draft(1, 'Versión inicial', 'Contenido original.', 10, 20, 2, 'easy'),
        );
        $repository->save($recipe);

        // Both requests read version 1 before the first request commits version 2.
        $staleRequest = $repository->get($id);
        $winningRequest = $repository->get($id);
        self::assertNotNull($staleRequest);
        self::assertNotNull($winningRequest);

        $winningRequest->addVersion(RecipeVersion::draft(2, 'Versión ganadora', 'Guardado confirmado.', 10, 20, 2, 'easy'));
        $repository->saveNewVersion($winningRequest, 1);

        $staleRequest->addVersion(RecipeVersion::draft(2, 'Versión obsoleta', 'No debe sobrescribir.', 10, 20, 2, 'easy'));
        try {
            $repository->saveNewVersion($staleRequest, 1);
            self::fail('A stale save must be rejected after a concurrent version commit.');
        } catch (\App\Recipe\Domain\Exception\RecipeVersionConflict $exception) {
            self::assertSame(2, $exception->currentVersion);
        }

        $connection = $entityManager->getConnection();
        self::assertSame(2, (int) $connection->fetchOne(
            'SELECT MAX(version_number) FROM recipe_version WHERE recipe_id = :id',
            ['id' => $id->value()],
        ));
        self::assertSame('Versión ganadora', $connection->fetchOne(
            'SELECT title FROM recipe_version WHERE recipe_id = :id AND version_number = 2',
            ['id' => $id->value()],
        ));
    }

    public function testPublishedVersionConstraintIsEnforcedByPostgres(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $userId = Uuid::v7()->toRfc4122();
        $recipeId = Uuid::v7()->toRfc4122();

        $entityManager->persist(new UserRecord(
            $userId,
            'published-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'constraint-' . substr(str_replace('-', '', $recipeId), 0, 10),
            'author_id' => $userId,
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => 'First',
        ]);

        $this->expectException(UniqueConstraintViolationException::class);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 2,
            'status' => 'published',
            'title' => 'Second',
        ]);
    }

    public function testRecipeRequiresExistingAuthor(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $connection->insert('recipe', [
            'id' => Uuid::v7()->toRfc4122(),
            'slug' => 'invalid-author-' . bin2hex(random_bytes(4)),
            'author_id' => Uuid::v7()->toRfc4122(),
        ]);
    }
}
