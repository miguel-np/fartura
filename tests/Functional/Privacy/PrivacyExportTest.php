<?php

declare(strict_types=1);

namespace App\Tests\Functional\Privacy;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Domain\Model\MediaAsset;
use App\Privacy\Infrastructure\Persistence\Doctrine\DoctrineAccountExportReader;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Review\Application\CommunityService;
use App\Review\Application\ModerationService;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

final class PrivacyExportTest extends FunctionalWebTestCase
{
    public function testExportRequiresAuthenticationAndContainsOnlyOwnDataWithoutCredentials(): void
    {
        $client = static::createClient();
        $client->request('GET', '/es/cuenta/privacidad/exportar');
        self::assertResponseRedirects('/es/acceder');

        $owner = $this->givenUser('owner');
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $secret = $cipher->encrypt('JBSWY3DPEHPK3PXP');
        $recovery = password_hash('ABCDE-12345', PASSWORD_BCRYPT);
        $owner->enableTwoFactor($secret, [$recovery]);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $other = $this->givenUser('other');
        $ownerRecipe = $this->givenRecipe($owner, 'Receta de la cuenta');
        $otherRecipe = $this->givenRecipe($other, 'Receta de otra cuenta');
        $community = static::getContainer()->get(CommunityService::class);
        $media = static::getContainer()->get(MediaAssetRepository::class);
        $collections = [];
        $reviews = [];
        $reports = [];
        $mediaIds = [];
        foreach ([[$owner, $ownerRecipe, $otherRecipe], [$other, $otherRecipe, $ownerRecipe]] as [$user, $recipe, $favorited]) {
            $actorId = $user->getUserId();
            self::assertTrue($community->toggleFavorite($actorId, $favorited));
            $id = $community->createCollection($actorId, 'Colección ' . $user->id());
            $community->addRecipeToCollection($actorId, $id, $favorited);
            $collections[$user->id()] = $id;
            $reviews[$user->id()] = $community->addReview($actorId, $favorited, 4, 'Opinión propia de prueba.');
            $reports[$user->id()] = static::getContainer()->get(ModerationService::class)->createReport($user->id(), 'recipe', $favorited, 'other')['id'];
            $assetId = Uuid::v7()->toRfc4122();
            $mediaIds[$user->id()] = $assetId;
            $media->save(MediaAsset::pending($assetId, $user->id(), 'recipes/original/' . $assetId . '.png', 'image/png', 8, 8, 32));
        }

        self::assertSame(10, $this->countExportQueries($owner->id()));

        $emptyCollectionId = $community->createCollection($owner->getUserId(), 'Colección vacía');
        $secondCollectionId = $community->createCollection($owner->getUserId(), 'Otra colección');
        $community->addRecipeToCollection($owner->getUserId(), $secondCollectionId, $ownerRecipe);

        self::assertSame(10, $this->countExportQueries($owner->id()));

        $this->loginVerified($client, $owner);
        $client->request('GET', '/es/cuenta/privacidad/exportar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-disposition', 'attachment; filename="fartura-data.json"');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $client->getResponse()->headers->get('Cache-Control'));
        $json = (string) $client->getResponse()->getContent();
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['schema_version']);
        self::assertSame($owner->id(), $data['account']['id']);
        self::assertSame($owner->email(), $data['account']['email']);
        self::assertSame([$ownerRecipe], array_column($data['recipes'], 'id'));
        self::assertSame('Receta de la cuenta', $data['recipes'][0]['localizations'][0]['title']);
        self::assertSame([$otherRecipe], array_column($data['favorites'], 'recipe_id'));
        $byCollection = array_column($data['collections'], null, 'id');
        self::assertCount(3, $byCollection);
        self::assertSame([$otherRecipe], array_column($byCollection[$collections[$owner->id()]]['items'], 'recipe_id'));
        self::assertSame([], $byCollection[$emptyCollectionId]['items']);
        self::assertSame([$ownerRecipe], array_column($byCollection[$secondCollectionId]['items'], 'recipe_id'));
        self::assertArrayNotHasKey('collection_id', $byCollection[$secondCollectionId]['items'][0]);
        self::assertSame(['id', 'slug', 'author_id', 'localizations', 'slug_history'], array_keys($data['recipes'][0]));
        self::assertSame($ownerRecipe, $data['recipes'][0]['slug_history'][0]['recipe_id']);
        self::assertSame([], $data['media'][0]['variants']);
        self::assertSame([$reviews[$owner->id()]], array_column($data['reviews'], 'id'));
        self::assertSame([$otherRecipe], array_column($data['ratings'], 'recipe_id'));
        self::assertSame(4, (int) $data['ratings'][0]['rating']);
        self::assertSame([$reports[$owner->id()]], array_column($data['reports'], 'id'));
        self::assertSame([$mediaIds[$owner->id()]], array_column($data['media'], 'id'));
        foreach ([$owner->getPassword(), $secret['nonce'], $secret['ciphertext'], $recovery, 'JBSWY3DPEHPK3PXP', $other->email(), $collections[$other->id()], $reviews[$other->id()], $reports[$other->id()], $mediaIds[$other->id()]] as $notExported) {
            self::assertStringNotContainsString($notExported, $json);
        }
        self::assertArrayNotHasKey('password_hash', $data['account']);
        self::assertArrayNotHasKey('two_factor_secret', $data['account']);
        self::assertArrayNotHasKey('two_factor_recovery_codes', $data['account']);
    }

    public function testAccountDeletionRejectsInvalidCsrfPasswordAndSecondFactorWithoutChangingAccount(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser('protected');
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $owner->enableTwoFactor($cipher->encrypt('JBSWY3DPEHPK3PXP'), []);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $id = $owner->id();
        $this->loginVerified($client, $owner);
        $client->request('POST', '/es/cuenta/privacidad/eliminar', ['_token' => 'invalid', 'current_password' => 'synthetic-password']);
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', '/es/cuenta/privacidad');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/eliminar"]')->form(['current_password' => 'incorrect', 'second_factor' => 'invalid']);
        $client->submit($form);
        self::assertResponseRedirects('/es/cuenta/privacidad', 303);

        $crawler = $client->followRedirect();
        $form = $crawler->filter('form[action$="/eliminar"]')->form(['current_password' => 'synthetic-password', 'second_factor' => 'invalid']);
        $client->submit($form);
        self::assertResponseRedirects('/es/cuenta/privacidad', 303);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame($owner->email(), $connection->fetchOne('SELECT email FROM app_user WHERE id = :id', ['id' => $id]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT CASE WHEN is_active THEN 1 ELSE 0 END FROM app_user WHERE id = :id', ['id' => $id]));
    }

    public function testExportOfAnEmptyAccountDoesNotInventRecords(): void
    {
        static::createClient();
        $owner = $this->givenUser('empty');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $data = (new DoctrineAccountExportReader($connection))->read($owner->id());

        self::assertSame(['recipes' => [], 'favorites' => [], 'collections' => [], 'reviews' => [], 'ratings' => [], 'reports' => [], 'media' => []], $data);
    }

    public function testInvalidMediaVariantsAreNotSilentlyExportedAsAnEmptyList(): void
    {
        static::createClient();
        $owner = $this->givenUser('invalid-media');
        $assetId = Uuid::v7()->toRfc4122();
        $media = static::getContainer()->get(MediaAssetRepository::class);
        $media->save(MediaAsset::pending($assetId, $owner->id(), 'recipes/original/' . $assetId . '.png', 'image/png', 8, 8, 32));
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE media_asset SET variants = CAST(:variants AS jsonb) WHERE id = :id', ['id' => $assetId, 'variants' => '42']);

        $this->expectException(UnexpectedValueException::class);
        (new DoctrineAccountExportReader($connection))->read($owner->id());
    }

    private function countExportQueries(string $userId): int
    {
        $logger = new class extends AbstractLogger {
            public int $queries = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    ++$this->queries;
                }
            }
        };
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($logger)]);
        $parameters = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->getParams();
        $connection = DriverManager::getConnection($parameters, $configuration);
        try {
            (new DoctrineAccountExportReader($connection))->read($userId);

            return $logger->queries;
        } finally {
            $connection->close();
        }
    }

    private function loginVerified(KernelBrowser $client, UserRecord $user): void
    {
        $client->loginUser($user);
        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/verificar');
        self::assertResponseIsSuccessful();
        $totp = static::getContainer()->get(TotpService::class);
        $form = $crawler->selectButton('Verificar')->form(['code' => $totp->code('JBSWY3DPEHPK3PXP', intdiv(time(), 30))]);
        $client->submit($form);
        self::assertTrue($client->getResponse()->isRedirect());
    }

    private function givenUser(string $kind): UserRecord
    {
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'privacy-' . $kind . '-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash('synthetic-password', PASSWORD_BCRYPT),
        );
        $user->changePublicDisplayName('Usuario de prueba');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function givenRecipe(UserRecord $owner, string $title): string
    {
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('privacy-' . str_replace('-', '', $id->value())), $owner->id(), $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return $id->value();
    }
}
