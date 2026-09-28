<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\ImageUploadService;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ImageUploadServiceTest extends TestCase
{
    public function testUploadPersistsPrivateOriginalAndQueuesProcessing(): void
    {
        $image = imagecreatetruecolor(100, 50);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        self::assertIsString($contents);

        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::once())->method('putPrivate')
            ->with(
                self::callback(static fn(string $path): bool => str_starts_with($path, 'recipes/original/')),
                $contents,
                'image/png',
            );

        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->expects(self::once())->method('save');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with(self::isInstanceOf(\App\Media\Application\GenerateImageVariantsMessage::class))
            ->willReturn(new Envelope(new \App\Media\Application\GenerateImageVariantsMessage('probe')));

        $asset = (new ImageUploadService($storage, $repository, $bus))->store($contents, 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');

        self::assertSame('pending', $asset->status()->value);
        self::assertSame('image/png', $asset->mimeType());
        self::assertSame(100, $asset->width());
        self::assertSame(50, $asset->height());
    }

    public function testRejectsUnsupportedContent(): void
    {
        $service = new ImageUploadService(
            $this->createMock(ObjectStorage::class),
            $this->createMock(MediaAssetRepository::class),
            $this->createMock(MessageBusInterface::class),
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->store('not an image', 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');
    }
}
