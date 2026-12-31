<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Media\Application\GenerateImageVariantsHandler;
use App\Media\Application\GenerateImageVariantsMessage;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Recipe\Application\RecipeCoverSelectionRepository;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class EditorialCoverWorkflowTest extends FunctionalWebTestCase
{
    public function testCoverScreenIsLimitedToDesignatedOwnerAndLocalized(): void
    {
        $client = static::createClient();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-owner-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic', ['ROLE_EDITOR']);
        $other = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-foreign-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic', ['ROLE_EDITOR']);
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($owner);
        $manager->persist($other);
        $manager->flush();
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $foreignId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipes->save(Recipe::create($id, Slug::fromString('cover-owner-' . bin2hex(random_bytes(6))), $owner->id(), RecipeVersion::draft(1, 'Own')));
        $recipes->save(Recipe::create($foreignId, Slug::fromString('cover-foreign-' . bin2hex(random_bytes(6))), $other->id(), RecipeVersion::draft(1, 'Foreign')));
        $this->designatePublisher($owner);
        $client->loginUser($other);
        $client->request('GET', '/es/editor/recetas/' . $id->value() . '/portada');
        self::assertResponseStatusCodeSame(403);
        $client->loginUser($owner);
        $client->request('GET', '/es/editor/recetas/' . $foreignId->value() . '/portada');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/es/editor/recetas/' . $foreignId->value() . '/portada/estado');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/gl/editor/receitas/' . $id->value() . '/portada');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Portada da receita');
        $client->request('GET', '/gl/editor/receitas/' . $id->value() . '/portada/preview/' . Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
    }

    public function testCoverUploadSharesTheExistingMediaRateLimit(): void
    {
        $client = static::createClient();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-limit-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic', ['ROLE_EDITOR']);
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($owner);
        $manager->flush();
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        static::getContainer()->get(RecipeRepository::class)->save(Recipe::create($recipeId, Slug::fromString('cover-limit-' . bin2hex(random_bytes(6))), $owner->id(), RecipeVersion::draft(1, 'Rate limit')));
        $url = '/es/editor/recetas/' . $recipeId->value() . '/portada';
        $this->designatePublisher($owner);
        $client->loginUser($owner);
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[data-cover-upload] input[name="_token"]')->attr('value');
        $mediaToken = $this->editorialMediaToken($client, 'upload');
        for ($i = 0; $i < 5; ++$i) {
            $client->request('POST', '/api/editor/media', server: ['HTTP_X_CSRF_TOKEN' => $mediaToken]);
            self::assertResponseStatusCodeSame(422);
        }
        $client->request('POST', $url, ['cover_action' => 'upload', 'expected_current' => '', 'expected_pending' => '', '_token' => $token]);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
    }

    public function testAuthorCanUploadPreviewAndApplyCoverWithoutPublishingOrChangingDraft(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-ui-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic', ['ROLE_EDITOR']);
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($owner);
        $manager->flush();
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save(Recipe::create($recipeId, Slug::fromString('cover-ui-' . bin2hex(random_bytes(6))), $owner->id(), RecipeVersion::draft(1, 'Borrador intacto')));
        $url = '/es/editor/recetas/' . $recipeId->value() . '/portada';
        $this->designatePublisher($owner);
        $client->loginUser($owner);
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-cover-upload] input[type="file"]');
        $token = (string) $crawler->filter('form[data-cover-upload] input[name="_token"]')->attr('value');
        // PHP drops multipart fields when post_max_size is exceeded; report the
        // real size problem to the authorized author rather than a misleading CSRF error.
        $client->request('POST', $url, server: ['CONTENT_LENGTH' => '11534336']);
        self::assertResponseStatusCodeSame(413);
        self::assertSelectorTextContains('[role="alert"]', 'No se pudo validar la imagen');
        $image = tempnam(sys_get_temp_dir(), 'fartura-cover-ui-');
        self::assertNotFalse($image);
        $stored = [];
        $storage = static::getContainer()->get(ObjectStorage::class);
        try {
            self::assertTrue(imagepng(imagecreatetruecolor(8, 8), $image));
            $client->request('POST', $url, ['cover_action' => 'upload', 'expected_current' => '', 'expected_pending' => ''], ['file' => new UploadedFile($image, 'cover.png', 'image/png', UPLOAD_ERR_OK, true)]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $url, ['cover_action' => 'upload', 'expected_current' => '', 'expected_pending' => '', '_token' => $token], ['file' => new UploadedFile($image, 'cover.png', 'image/png', UPLOAD_ERR_OK, true)]);
            self::assertResponseRedirects($url, 303);
            $selection = static::getContainer()->get(RecipeCoverSelectionRepository::class);
            $pending = $selection->read($recipeId, $owner->id());
            self::assertNotNull($pending);
            self::assertNull($pending->currentId);
            self::assertNotNull($pending->pendingId);
            $assets = static::getContainer()->get(MediaAssetRepository::class);
            $asset = $assets->get($pending->pendingId);
            self::assertNotNull($asset);
            $stored[] = $asset->originalPath();
            $client->followRedirect();
            self::assertSelectorTextContains('[data-cover-state]', 'pendiente');
            self::assertSelectorTextContains('.editorial-cover-recipe-name', 'Borrador intacto');
            $client->request('GET', $url . '/estado');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            self::assertSame(['pendingId' => $pending->pendingId, 'status' => 'pending'], json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $client->request('GET', $url . '/preview/' . $pending->pendingId);
            self::assertResponseStatusCodeSame(404);
            $handler = static::getContainer()->get(GenerateImageVariantsHandler::class);
            $handler(new GenerateImageVariantsMessage($pending->pendingId));
            $asset = $assets->get($pending->pendingId);
            self::assertNotNull($asset);
            foreach ($asset->variants() as $variant) {
                $stored[] = $variant['path'];
            }
            $client->request('GET', $url . '/estado');
            self::assertResponseIsSuccessful();
            self::assertSame(['pendingId' => $pending->pendingId, 'status' => 'ready'], json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $client->request('GET', $url);
            self::assertSelectorTextContains('[data-cover-state]', 'lista');
            $client->request('GET', $url . '/preview/' . $pending->pendingId);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('content-type', 'image/webp');
            $client->request('POST', $url, ['cover_action' => 'apply', 'expected_current' => '', 'expected_pending' => $pending->pendingId, '_token' => $token]);
            self::assertResponseRedirects($url, 303);
            $applied = $selection->read($recipeId, $owner->id());
            self::assertNotNull($applied);
            self::assertSame($pending->pendingId, $applied->currentId);
            self::assertNull($applied->pendingId);
            self::assertSame('Borrador intacto', $recipes->get($recipeId)?->versions()[0]->title());

            // A valid metadata header with missing pixel data demonstrates real worker failure.
            $header = pack('NNCCCCC', 8, 8, 8, 2, 0, 0, 0);
            $brokenPath = tempnam(sys_get_temp_dir(), 'fartura-cover-broken-');
            self::assertNotFalse($brokenPath);
            try {
                file_put_contents($brokenPath, "\x89PNG\r\n\x1a\n" . pack('N', strlen($header)) . 'IHDR' . $header . pack('N', crc32('IHDR' . $header)));
                $client->request('POST', $url, ['cover_action' => 'upload', 'expected_current' => $applied->currentId, 'expected_pending' => '', '_token' => $token], ['file' => new UploadedFile($brokenPath, 'broken.png', 'image/png', UPLOAD_ERR_OK, true)]);
                self::assertResponseRedirects($url, 303);
                $broken = $selection->read($recipeId, $owner->id());
                self::assertNotNull($broken?->pendingId);
                self::assertSame($applied->currentId, $broken->currentId);
                $brokenAsset = $assets->get($broken->pendingId);
                self::assertNotNull($brokenAsset);
                $stored[] = $brokenAsset->originalPath();
                try {
                    $handler(new GenerateImageVariantsMessage($broken->pendingId));
                    self::fail('Broken synthetic pixels must fail processing.');
                } catch (\InvalidArgumentException $expectedFailure) {
                    self::assertStringContainsString('decode source image', $expectedFailure->getMessage());
                }
                $client->request('GET', $url);
                self::assertSelectorTextContains('[data-cover-state]', 'No se pudo procesar');
                self::assertSelectorExists('#current-cover + img, section[aria-labelledby="current-cover"] img');
                $client->request('POST', $url, ['cover_action' => 'apply', 'expected_current' => $applied->currentId, 'expected_pending' => $broken->pendingId, '_token' => $token]);
                self::assertResponseStatusCodeSame(409);
                self::assertSame($applied->currentId, $selection->read($recipeId, $owner->id())?->currentId);
                $client->request('POST', $url, ['cover_action' => 'cancel', 'expected_current' => $applied->currentId, 'expected_pending' => $broken->pendingId, '_token' => $token]);
                self::assertResponseRedirects($url, 303);
                self::assertNull($selection->read($recipeId, $owner->id())?->pendingId);
                self::assertSame($applied->currentId, $selection->read($recipeId, $owner->id())?->currentId);
            } finally {
                unlink($brokenPath);
            }
            $client->request('GET', '/media/recipes/' . $recipeId->value() . '/cover/thumb.webp');
            self::assertResponseStatusCodeSame(404, 'The draft must remain private.');
        } finally {
            unlink($image);
            foreach ($stored as $path) {
                $storage->delete($path);
            }
        }
    }
}
