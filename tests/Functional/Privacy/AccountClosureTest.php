<?php

declare(strict_types=1);

namespace App\Tests\Functional\Privacy;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Media\Domain\Model\MediaAsset;
use App\Privacy\Application\Closure\AccountClosureCleanup;
use App\Privacy\Application\Closure\AccountClosureCleanupMessage;
use App\Privacy\Application\Closure\AccountClosureConflict;
use App\Privacy\Application\Closure\AccountSessionRevoker;
use App\Privacy\Application\PrivacyService;
use App\Privacy\Infrastructure\Messenger\MessengerAccountClosureCleanupDispatcher;
use App\Privacy\Infrastructure\Persistence\Doctrine\DoctrineAccountClosureCleanupStore;
use App\Privacy\Infrastructure\Persistence\Doctrine\DoctrineAccountClosureRepository;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\DoctrineAccountAnonymizer;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class AccountClosureTest extends FunctionalWebTestCase
{
    public function testDatabaseRollbackDoesNotDestroyObjectsOrRevokeSessions(): void
    {
        static::createClient();
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'closure-' . bin2hex(random_bytes(6)) . '@example.test', password_hash('synthetic-password', PASSWORD_BCRYPT));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($user);
        $manager->flush();
        $id = $user->id();
        $assetId = Uuid::v7()->toRfc4122();
        $path = 'recipes/original/' . $assetId . '.png';
        static::getContainer()->get(MediaAssetRepository::class)->save(MediaAsset::pending($assetId, $id, $path, 'image/png', 8, 8, 32));
        $connection = $manager->getConnection();

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $service = new PrivacyService(
            new DoctrineAccountClosureRepository($connection, new DoctrineAccountAnonymizer($manager), new DoctrineAccountClosureCleanupStore($connection)),
            new MessengerAccountClosureCleanupDispatcher($bus),
            new NullLogger(),
        );

        // Only this synthetic account is affected by the injected database failure.
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_reject_account_closure() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic account closure rollback'; END; $$
            SQL);
        $connection->executeStatement(
            sprintf("CREATE TRIGGER test_account_closure_failure BEFORE DELETE ON media_asset FOR EACH ROW WHEN (OLD.id = '%s'::uuid) EXECUTE FUNCTION test_reject_account_closure()", $assetId),
        );
        try {
            try {
                $service->deleteAccount($id, $user->getSessionVersion());
                self::fail('Expected the synthetic database failure.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('synthetic account closure rollback', $exception->getMessage());
            }
            self::assertSame($user->getUserId(), $connection->fetchOne('SELECT id::text FROM app_user WHERE id = :id AND is_active = TRUE', ['id' => $id]));
            self::assertSame($path, $connection->fetchOne('SELECT original_path FROM media_asset WHERE id = :id', ['id' => $assetId]));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :user_id', ['user_id' => $id]));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_account_closure_failure ON media_asset');
            $connection->executeStatement('DROP FUNCTION test_reject_account_closure()');
        }
    }

    public function testSuccessfulClosureDetachesOwnedCoverWithoutRemovingPublishedRecipes(): void
    {
        static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'closure-owner-' . bin2hex(random_bytes(6)) . '@example.test', password_hash('synthetic-password', PASSWORD_BCRYPT));
        $other = new UserRecord(Uuid::v7()->toRfc4122(), 'closure-other-' . bin2hex(random_bytes(6)) . '@example.test', password_hash('synthetic-password', PASSWORD_BCRYPT));
        $manager->persist($owner);
        $manager->persist($other);
        $manager->flush();
        $media = static::getContainer()->get(MediaAssetRepository::class);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $ownership = [];
        foreach ([$owner, $other] as $user) {
            $assetId = Uuid::v7()->toRfc4122();
            $asset = MediaAsset::pending($assetId, $user->id(), 'recipes/original/' . $assetId . '.png', 'image/png', 8, 8, 32);
            $asset->markReady(['thumb' => ['path' => 'recipes/variants/' . $assetId . '/thumb.webp', 'width' => 8, 'height' => 8, 'bytes' => 32, 'mimeType' => 'image/webp']]);
            $media->save($asset);
            $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
            $version = RecipeVersion::draft(1, 'Receta de prueba de cierre de cuenta');
            $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
            $version->addStep(new RecipeStep(1, 'Preparar.'));
            $recipe = Recipe::create($recipeId, Slug::fromString('closure-' . str_replace('-', '', $recipeId->value())), $user->id(), $version);
            $recipe->attachCoverMedia($assetId);
            $recipes->save($recipe);
            $recipe->publishVersion(1);
            $recipes->publish($recipe, 1, 'es');
            $ownership[$user->id()] = ['asset' => $assetId, 'recipe' => $recipeId->value()];
        }

        $connection = $manager->getConnection();
        $ratingService = static::getContainer()->get(\App\Review\Application\RecipeRatingService::class);
        $ratingService->save($owner->id(), $ownership[$other->id()]['recipe'], 3);
        $ratingService->save($other->id(), $ownership[$owner->id()]['recipe'], 4);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use ($connection, $owner): Envelope {
            self::assertInstanceOf(AccountClosureCleanupMessage::class, $message);
            self::assertSame($owner->id(), $message->userId);
            self::assertFalse($connection->isTransactionActive());
            self::assertFalse($connection->fetchOne('SELECT 1 FROM app_user WHERE id = :id AND is_active = TRUE', ['id' => $owner->id()]));

            return new Envelope($message);
        });
        (new PrivacyService(
            new DoctrineAccountClosureRepository($connection, new DoctrineAccountAnonymizer($manager), new DoctrineAccountClosureCleanupStore($connection)),
            new MessengerAccountClosureCleanupDispatcher($bus),
            new NullLogger(),
        ))->deleteAccount($owner->id(), $owner->getSessionVersion());
        $row = $connection->fetchAssociative('SELECT author_id::text AS author, cover_media_id::text AS cover, deleted_at FROM recipe WHERE id = :id', ['id' => $ownership[$owner->id()]['recipe']]);
        self::assertIsArray($row);
        self::assertSame($owner->id(), $row['author']);
        self::assertNull($row['deleted_at']);
        self::assertNull($row['cover'], 'A retained public recipe must not reference the removed account media.');
        self::assertSame($ownership[$other->id()]['asset'], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $ownership[$other->id()]['recipe']]));
        self::assertSame($other->id(), $connection->fetchOne('SELECT id::text FROM app_user WHERE id = :id AND is_active = TRUE', ['id' => $other->id()]));
        self::assertFalse($connection->fetchOne('SELECT id FROM app_user WHERE id = :id AND is_active = TRUE', ['id' => $owner->id()]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_rating WHERE user_id = :user', ['user' => $owner->id()]));
        self::assertSame(4, (int) $connection->fetchOne('SELECT rating FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe', ['user' => $other->id(), 'recipe' => $ownership[$owner->id()]['recipe']]));
        self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :user_id', ['user_id' => $owner->id()]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :user_id', ['user_id' => $other->id()]));
    }


    public function testHttpClosureConfirmsInactiveAccountAndRejectsOldCredentials(): void
    {
        $client = static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $email = 'closure-http-' . bin2hex(random_bytes(6)) . '@example.test';
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, password_hash('synthetic-password', PASSWORD_BCRYPT));
        $manager->persist($user);
        $manager->flush();
        $id = $user->id();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/es/cuenta/privacidad');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/eliminar"]')->form(['current_password' => 'synthetic-password']);
        $client->submit($form);
        self::assertResponseRedirects('/es/acceder', 303);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success[role="status"]', 'Tu cuenta se ha cerrado');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertFalse($connection->fetchOne('SELECT 1 FROM app_user WHERE id = :id AND is_active = TRUE', ['id' => $id]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :id', ['id' => $id]));

        $client->request('GET', '/es/cuenta/privacidad/exportar');
        self::assertResponseRedirects('/es/acceder');
        $crawler = $client->followRedirect();
        $form = $crawler->filter('form[action="/es/acceder"]')->form(['_username' => $email, '_password' => 'synthetic-password']);
        $client->submit($form);
        $client->followRedirect();
        self::assertSelectorExists('#login-error');
    }


    public function testQueueAndStorageFailuresLeaveRecoverableCleanupAfterAnonymization(): void
    {
        static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'closure-retry-' . bin2hex(random_bytes(6)) . '@example.test', password_hash('synthetic-password', PASSWORD_BCRYPT));
        $manager->persist($owner);
        $manager->flush();
        $assetId = Uuid::v7()->toRfc4122();
        $path = 'recipes/original/' . $assetId . '.png';
        static::getContainer()->get(MediaAssetRepository::class)->save(MediaAsset::pending($assetId, $owner->id(), $path, 'image/png', 8, 8, 32));
        $connection = $manager->getConnection();
        $store = new DoctrineAccountClosureCleanupStore($connection);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new RuntimeException('synthetic queue outage'));
        (new PrivacyService(
            new DoctrineAccountClosureRepository($connection, new DoctrineAccountAnonymizer($manager), $store),
            new MessengerAccountClosureCleanupDispatcher($bus),
            new NullLogger(),
        ))->deleteAccount($owner->id(), $owner->getSessionVersion());

        self::assertFalse($connection->fetchOne('SELECT 1 FROM app_user WHERE id = :id AND is_active = TRUE', ['id' => $owner->id()]));
        self::assertCount(5, $store->pending($owner->id()));
        self::assertFalse($connection->fetchOne('SELECT 1 FROM media_asset WHERE id = :id', ['id' => $assetId]));
        $attempts = 0;
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::exactly(5))->method('delete')->willReturnCallback(static function (string $objectPath) use ($path, &$attempts): void {
            if ($objectPath === $path && 1 === ++$attempts) {
                throw new RuntimeException('synthetic storage outage');
            }
        });
        $sessions = $this->createMock(AccountSessionRevoker::class);
        $sessions->expects(self::once())->method('revokeAll')->with($owner->id());
        $cleanup = new AccountClosureCleanup($store, $storage, $sessions, new NullLogger());
        $first = $cleanup->process($owner->id());
        self::assertSame(4, $first->completed);
        self::assertSame(1, $first->failed);
        self::assertCount(1, $store->pending($owner->id()));
        self::assertSame($path, $store->pending($owner->id())[0]->objectPath);
        $second = $cleanup->process($owner->id());
        self::assertSame(1, $second->completed);
        self::assertSame(0, $second->failed);
        self::assertSame([], $store->pending($owner->id()));
    }

    public function testOldSessionConfirmationCannotCloseTheAccount(): void
    {
        static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'closure-version-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($owner);
        $manager->flush();
        $expected = $owner->getSessionVersion();
        $owner->revokeSessions();
        $manager->flush();
        $connection = $manager->getConnection();
        $store = new DoctrineAccountClosureCleanupStore($connection);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        try {
            (new PrivacyService(
                new DoctrineAccountClosureRepository($connection, new DoctrineAccountAnonymizer($manager), $store),
                new MessengerAccountClosureCleanupDispatcher($bus),
                new NullLogger(),
            ))->deleteAccount($owner->id(), $expected);
            self::fail('Stale confirmation must be rejected.');
        } catch (AccountClosureConflict) {
            self::assertTrue($owner->isActive());
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_closure_cleanup WHERE user_id = :id', ['id' => $owner->id()]));
        }
    }

}
