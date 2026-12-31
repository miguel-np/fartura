<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Media\Application\GenerateImageVariantsHandler;
use App\Media\Application\GenerateImageVariantsMessage;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class PublicRecipeCoverTest extends FunctionalWebTestCase
{
    public function testCoverRequestsRevalidatePublicationAndNeverReuseAnUnavailableRecipe(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder', ['ROLE_EDITOR']);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($owner);
        $entityManager->flush();
        $connection = $entityManager->getConnection();

        $uploadPath = tempnam(sys_get_temp_dir(), 'fartura-cover-');
        self::assertNotFalse($uploadPath);
        $storage = static::getContainer()->get(ObjectStorage::class);
        $storedPaths = [];

        try {
            $inputImage = imagecreatetruecolor(8, 8);
            self::assertTrue(imagepng($inputImage, $uploadPath));
            $this->designatePublisher($owner);
            $client->loginUser($owner);
            $token = $this->editorialMediaToken($client, 'upload');
            $client->request(
                'POST',
                '/api/editor/media',
                [],
                ['file' => new UploadedFile($uploadPath, 'cover.png', 'image/png', UPLOAD_ERR_OK, true)],
                ['HTTP_X_CSRF_TOKEN' => $token],
            );
            self::assertResponseStatusCodeSame(202);
            $upload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $assetId = $upload['id'];
            self::assertSame('pending', $upload['status']);
            $storedPaths[] = $upload['original']['path'];

            $handler = static::getContainer()->get(GenerateImageVariantsHandler::class);
            $handler(new GenerateImageVariantsMessage($assetId));
            $asset = static::getContainer()->get(MediaAssetRepository::class)->get($assetId);
            self::assertNotNull($asset);
            self::assertSame('ready', $asset->status()->value);
            foreach ($asset->variants() as $variant) {
                $storedPaths[] = $variant['path'];
                self::assertNotSame('', $storage->get($variant['path']));
            }

            self::assertEqualsCanonicalizing(['thumb', 'medium', 'large'], array_keys($asset->variants()));
            $image = $storage->get($asset->variants()['thumb']['path']);
            $client->getCookieJar()->clear();

            $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
            $version = RecipeVersion::draft(1, 'Receta con portada');
            $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
            $version->addStep(new RecipeStep(1, 'Preparar.'));
            $recipe = Recipe::create($recipeId, Slug::fromString('cover-' . str_replace('-', '', $recipeId->value())), $owner->id(), $version);
            $recipe->attachCoverMedia($assetId);
            $recipes = static::getContainer()->get(RecipeRepository::class);
            $recipes->save($recipe);
            $url = '/media/recipes/' . $recipeId->value() . '/cover/thumb.webp';

            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
            $recipe->publishVersion(1);
            $recipes->publish($recipe, 1, 'es');

            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('content-type', 'image/webp');
            self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
            self::assertSame($image, $client->getResponse()->getContent());
            $etag = $client->getResponse()->headers->get('ETag');
            self::assertNotNull($etag);
            $initialCacheControl = (string) $client->getResponse()->headers->get('Cache-Control');

            $client->request('GET', $url, [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
            self::assertResponseStatusCodeSame(304);
            $conditionalCacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
            self::assertResponseHeaderSame('etag', $etag);

            foreach ([
                ['UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe', 'UPDATE recipe_localization SET is_published = TRUE WHERE recipe_id = :recipe'],
                ['UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :recipe', 'UPDATE recipe_localized_slug SET is_public = TRUE WHERE recipe_id = :recipe'],
                ["UPDATE recipe_version SET status = 'draft' WHERE recipe_id = :recipe", "UPDATE recipe_version SET status = 'published' WHERE recipe_id = :recipe"],
                ['UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :recipe', 'UPDATE recipe SET deleted_at = NULL WHERE id = :recipe'],
                ["INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :recipe, 'hidden', CURRENT_TIMESTAMP)", "UPDATE content_moderation SET visibility = 'visible' WHERE target_type = 'recipe' AND target_id = :recipe"],
            ] as [$hide, $restore]) {
                $connection->executeStatement($hide, ['recipe' => $recipeId->value()]);
                $client->request('GET', $url, [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
                self::assertResponseStatusCodeSame(404);
                $client->request('GET', $url);
                self::assertResponseStatusCodeSame(404);
                $connection->executeStatement($restore, ['recipe' => $recipeId->value()]);
                $client->request('GET', $url, [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
                self::assertResponseStatusCodeSame(304);
            }
            foreach ([$initialCacheControl, $conditionalCacheControl] as $cacheControl) {
                self::assertStringContainsString('max-age=0', $cacheControl);
                self::assertStringContainsString('must-revalidate', $cacheControl);
                self::assertStringContainsString('no-cache', $cacheControl);
                self::assertStringNotContainsString('immutable', $cacheControl);
            }
            $client->request('GET', '/media/recipes/not-a-uuid/cover/thumb.webp');
            self::assertResponseStatusCodeSame(404);
        } finally {
            unlink($uploadPath);
            foreach ($storedPaths as $storedPath) {
                $storage->delete($storedPath);
            }
        }
    }
}
