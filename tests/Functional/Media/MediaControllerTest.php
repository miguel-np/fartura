<?php

declare(strict_types=1);

namespace App\Tests\Functional\Media;

use App\Media\Infrastructure\Persistence\Doctrine\Entity\MediaAssetRecord;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class MediaControllerTest extends FunctionalWebTestCase
{
    public function testEditorCanUploadImageAndQueueProcessing(): void
    {
        $client = static::createClient();
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'media-editor-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        );

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        $path = tempnam(sys_get_temp_dir(), 'fartura-media-');
        self::assertNotFalse($path);
        $image = imagecreatetruecolor(80, 40);
        imagefill($image, 0, 0, 0xFFFFFF);
        imagepng($image, $path);
        unset($image);

        try {
            $this->designatePublisher($user);
            $client->loginUser($user);
            $token = $this->editorialMediaToken($client, 'upload');
            $client->request(
                'POST',
                '/api/editor/media',
                [],
                ['file' => new UploadedFile($path, 'recipe.png', 'image/png', UPLOAD_ERR_OK, true)],
                ['HTTP_X_CSRF_TOKEN' => $token],
            );

            self::assertResponseStatusCodeSame(202);
            $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('pending', $payload['status']);

            $asset = $entityManager->getRepository(MediaAssetRecord::class)->find($payload['id']);
            self::assertInstanceOf(MediaAssetRecord::class, $asset);
            self::assertSame($user->getUserId(), $asset->uploaderId());
            self::assertSame('image/png', $asset->mimeType());
        } finally {
            @unlink($path);
        }
    }
}
