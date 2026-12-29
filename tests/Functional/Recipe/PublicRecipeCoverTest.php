<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Media\Domain\Model\MediaAsset;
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
use Symfony\Component\Uid\Uuid;

final class PublicRecipeCoverTest extends FunctionalWebTestCase
{
    public function testCoverRequestsRevalidatePublicationAndNeverReuseAnUnavailableRecipe(): void
    {
        $client = static::createClient();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder', ['ROLE_EDITOR']);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($owner);
        $entityManager->flush();
        $connection = $entityManager->getConnection();

        $assetId = Uuid::v7()->toRfc4122();
        $path = 'recipes/variants/' . $assetId . '/thumb.webp';
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagewebp($img);
        $image = ob_get_clean();
        self::assertIsString($image);
        $storage = static::getContainer()->get(ObjectStorage::class);
        $storage->putPrivate($path, $image, 'image/webp');
        $asset = MediaAsset::pending($assetId, $owner->id(), 'recipes/original/' . $assetId . '.png', 'image/png', 8, 8, strlen($image));
        $asset->markReady(['thumb' => ['path' => $path, 'width' => 8, 'height' => 8, 'bytes' => strlen($image), 'mimeType' => 'image/webp']]);
        static::getContainer()->get(MediaAssetRepository::class)->save($asset);

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Receta con portada');
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($recipeId, Slug::fromString('cover-' . str_replace('-', '', $recipeId->value())), $owner->id(), $version);
        $recipe->attachCoverMedia($assetId);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $url = '/media/recipes/' . $recipeId->value() . '/cover/thumb.webp';

        try {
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
            $storage->delete($path);
        }
    }
}
