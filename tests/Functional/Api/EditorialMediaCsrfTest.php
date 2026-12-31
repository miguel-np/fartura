<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class EditorialMediaCsrfTest extends FunctionalWebTestCase
{
    /** @return iterable<string, array{string, array<string, string>}> */
    public static function deniedRequests(): iterable
    {
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            yield $method . ' missing token same origin' => [$method, ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin']];
            yield $method . ' forged token cross origin' => [$method, ['HTTP_ORIGIN' => 'https://other.invalid', 'HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_X_CSRF_TOKEN' => 'forged-token']];
            yield $method . ' no browser metadata' => [$method, []];
        }
    }

    public function testTokensArePrivateAndRestrictedToTheCurrentSessionAndAction(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'media-token-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder', ['ROLE_EDITOR']);
        $reader = new UserRecord(Uuid::v7()->toRfc4122(), 'reader-token-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder', ['ROLE_USER']);
        $manager->persist($owner);
        $manager->persist($reader);
        $manager->flush();
        $this->designatePublisher($owner);

        $client->request('GET', '/api/editor/media/csrf');
        self::assertResponseStatusCodeSame(401);
        $client->loginUser($reader);
        $client->request('GET', '/api/editor/media/csrf');
        self::assertResponseStatusCodeSame(403);
        $client->getCookieJar()->clear();
        $client->loginUser($owner);
        $client->request('GET', '/api/editor/media/csrf');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertResponseHeaderSame('referrer-policy', 'no-referrer');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));
        $tokens = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsString($tokens['upload']);
        self::assertIsString($tokens['cover']);
        self::assertNotSame('', $tokens['upload']);
        self::assertNotSame('', $tokens['cover']);

        $client->request('POST', '/api/editor/media', ['X-CSRF-TOKEN' => $tokens['upload']]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/api/editor/media', server: ['HTTP_X_CSRF_TOKEN' => $tokens['cover']]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/api/editor/media', server: ['HTTP_X_CSRF_TOKEN' => $tokens['upload']]);
        self::assertResponseStatusCodeSame(422); // Token valid; only the image is missing.
        $firstSessionId = $client->getSession()->getId();
        self::ensureKernelShutdown();
        $secondClient = static::createClient();
        $secondClient->loginUser($owner);
        self::assertNotSame($firstSessionId, $secondClient->getSession()->getId());
        $secondClient->request('POST', '/api/editor/media', server: ['HTTP_X_CSRF_TOKEN' => $tokens['upload']]);
        self::assertResponseStatusCodeSame(403);
    }

    /** @param array<string, string> $headers */
    #[DataProvider('deniedRequests')]
    public function testRejectsUntrustedMediaMutationsWithoutSideEffects(string $method, array $headers): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'media-csrf-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder', ['ROLE_EDITOR']);
        $manager->persist($owner);
        $manager->flush();
        $this->designatePublisher($owner);
        $client->loginUser($owner);

        $connection = $manager->getConnection();
        $recipeId = Uuid::v7()->toRfc4122();
        $original = Uuid::v7()->toRfc4122();
        $replacement = Uuid::v7()->toRfc4122();
        foreach ([$original, $replacement] as $mediaId) {
            $connection->insert('media_asset', ['id' => $mediaId, 'uploader_id' => $owner->id(), 'original_path' => 'synthetic/' . $mediaId, 'mime_type' => 'image/png', 'width' => 1, 'height' => 1, 'byte_size' => 1, 'status' => 'ready', 'variants' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }
        $connection->insert('recipe', ['id' => $recipeId, 'slug' => 'csrf-cover-' . $recipeId, 'author_id' => $owner->id(), 'cover_media_id' => $original]);
        $connection->insert('recipe_version', ['id' => Uuid::v7()->toRfc4122(), 'recipe_id' => $recipeId, 'version_number' => 1, 'status' => 'draft', 'title' => 'Synthetic CSRF cover draft']);
        $headers['HTTP_ACCEPT_LANGUAGE'] = 'gl';

        if ('POST' === $method) {
            $path = tempnam(sys_get_temp_dir(), 'media-csrf-');
            self::assertNotFalse($path);
            try {
                self::assertTrue(imagepng(imagecreatetruecolor(8, 8), $path));
                $client->request('POST', '/api/editor/media', [], ['file' => new UploadedFile($path, 'synthetic.png', 'image/png', UPLOAD_ERR_OK, true)], $headers);
            } finally {
                @unlink($path);
            }
        } else {
            $client->request($method, '/api/editor/recipes/' . $recipeId . '/cover', server: $headers + ['CONTENT_TYPE' => 'application/json'], content: 'PUT' === $method ? json_encode(['mediaAssetId' => $replacement], JSON_THROW_ON_ERROR) : null);
        }

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertResponseHeaderSame('content-language', 'gl');
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('forbidden', $payload['error']['code']);
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM media_asset WHERE uploader_id = :owner', ['owner' => $owner->id()]));
        self::assertSame($original, $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $recipeId]));
    }
}
