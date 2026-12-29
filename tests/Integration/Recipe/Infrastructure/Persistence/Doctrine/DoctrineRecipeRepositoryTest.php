<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Exception\RecipeVersionConflict;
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

    public function testStalePublicationCannotEraseANewerEditorialVersion(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = Uuid::v7()->toRfc4122();
        $manager->persist(new UserRecord($owner, 'stale-publish-' . $owner . '@example.test', 'placeholder'));
        $manager->flush();
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Initial draft');
        $version->addIngredient(new RecipeIngredient('ingredient', '1', 'unit', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Prepare.'));
        $recipe = Recipe::create($id, Slug::fromString('stale-publish-' . $id->value()), $owner, $version);
        $recipes->save($recipe);
        $stale = $recipes->get($id);
        $winner = $recipes->get($id);
        self::assertNotNull($stale);
        self::assertNotNull($winner);
        $winner->addVersion(RecipeVersion::draft(2, 'Newer draft'));
        $recipes->saveNewVersion($winner, 1);

        $stale->publishVersion(1);
        try {
            $recipes->publish($stale, 1, 'es');
            self::fail('A stale publication must be rejected before writing.');
        } catch (RecipeVersionConflict $exception) {
            self::assertSame(2, $exception->currentVersion);
        }
        $connection = $manager->getConnection();
        self::assertSame('Newer draft', $connection->fetchOne('SELECT title FROM recipe_version WHERE recipe_id = :id AND version_number = 2', ['id' => $id->value()]));
        self::assertSame('draft', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id AND version_number = 1', ['id' => $id->value()]));
    }

    public function testStaleAggregateSaveCannotDiscardHistory(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = Uuid::v7()->toRfc4122();
        $manager->persist(new UserRecord($owner, 'stale-save-' . $owner . '@example.test', 'placeholder'));
        $manager->flush();
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipes->save(Recipe::create($id, Slug::fromString('stale-save-' . $id->value()), $owner, RecipeVersion::draft(1, 'Initial draft')));
        $stale = $recipes->get($id);
        $winner = $recipes->get($id);
        self::assertNotNull($stale);
        self::assertNotNull($winner);
        $winner->addVersion(RecipeVersion::draft(2, 'Version to preserve'));
        $recipes->saveNewVersion($winner, 1);
        try {
            $recipes->save($stale);
            self::fail('A stale aggregate must never remove persisted recipe history.');
        } catch (RecipeVersionConflict $exception) {
            self::assertSame(2, $exception->currentVersion);
        }
        self::assertSame('Version to preserve', $manager->getConnection()->fetchOne('SELECT title FROM recipe_version WHERE recipe_id = :id AND version_number = 2', ['id' => $id->value()]));
    }

    public function testSaveAndPublishNewVersionArchivesPreviousPublicationAtomically(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = Uuid::v7()->toRfc4122();
        $manager->persist(new UserRecord($owner, 'atomic-publish-' . $owner . '@example.test', 'placeholder'));
        $manager->flush();
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $first = RecipeVersion::draft(1, 'First publication');
        $first->addIngredient(new RecipeIngredient('ingredient', '1', 'unit', null, 1, false));
        $first->addStep(new RecipeStep(1, 'Prepare.'));
        $recipe = Recipe::create($id, Slug::fromString('atomic-publish-' . $id->value()), $owner, $first);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $second = RecipeVersion::draft(2, 'Second publication');
        $second->addIngredient(new RecipeIngredient('ingredient', '2', 'unit', null, 1, false));
        $second->addStep(new RecipeStep(1, 'Prepare again.'));
        $recipe->addVersion($second);
        $recipes->saveNewVersion($recipe, 1, 'es');
        $connection = $manager->getConnection();
        self::assertSame(['archived', 'published'], $connection->fetchFirstColumn('SELECT status FROM recipe_version WHERE recipe_id = :id ORDER BY version_number', ['id' => $id->value()]));
        self::assertSame('Second publication', $connection->fetchOne('SELECT l.title FROM recipe_localization l JOIN recipe_version v ON v.id = l.version_id WHERE v.recipe_id = :id AND v.status = :status AND l.is_published', ['id' => $id->value(), 'status' => 'published']));
    }

    public function testPublishingExistingRecipeDoesNotOverwriteAnIndependentlyUpdatedCover(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = Uuid::v7()->toRfc4122();
        $manager->persist(new UserRecord($owner, 'cover-race-' . $owner . '@example.test', 'placeholder'));
        $manager->flush();
        $connection = $manager->getConnection();
        $covers = [Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122()];
        foreach ($covers as $cover) {
            $connection->insert('media_asset', ['id' => $cover, 'uploader_id' => $owner, 'original_path' => 'synthetic/' . $cover, 'mime_type' => 'image/png', 'width' => 1, 'height' => 1, 'byte_size' => 1, 'status' => 'ready', 'variants' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $draft = RecipeVersion::draft(1, 'Original draft');
        $draft->addIngredient(new RecipeIngredient('ingredient', '1', 'unit', null, 1, false));
        $draft->addStep(new RecipeStep(1, 'Prepare.'));
        $recipe = Recipe::create($id, Slug::fromString('cover-race-' . $id->value()), $owner, $draft);
        $recipe->attachCoverMedia($covers[0]);
        $recipes->save($recipe);
        $stale = $recipes->get($id);
        self::assertNotNull($stale);
        // Independent mutation committed after the stale aggregate was read.
        $connection->update('recipe', ['cover_media_id' => $covers[1]], ['id' => $id->value()]);
        $manager->clear();
        $stale->publishVersion(1);
        $recipes->publish($stale, 1, 'es');
        self::assertSame($covers[1], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $id->value()]));
        self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $id->value()]));
        self::assertFalse($recipes->updateCoverMedia($id, Uuid::v7()->toRfc4122(), $covers[0]));
        $connection->update('media_asset', ['status' => 'pending'], ['id' => $covers[0]]);
        self::assertFalse($recipes->updateCoverMedia($id, $owner, $covers[0]));
        $connection->update('media_asset', ['status' => 'ready'], ['id' => $covers[0]]);
        self::assertTrue($recipes->updateCoverMedia($id, $owner, $covers[0]));
        self::assertSame($covers[0], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $id->value()]));
        self::assertTrue($recipes->updateCoverMedia($id, $owner, null));
        self::assertNull($connection->fetchOne('SELECT cover_media_id FROM recipe WHERE id = :id', ['id' => $id->value()]));
        self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $id->value()]));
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
