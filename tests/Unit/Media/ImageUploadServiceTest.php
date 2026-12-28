<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\ImageUploadService;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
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

        $service = new ImageUploadService($storage, $repository, $bus, $this->createStub(LoggerInterface::class));
        $asset = $service->store($contents, 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');

        self::assertSame('pending', $asset->status()->value);
        self::assertSame('image/png', $asset->mimeType());
        self::assertSame(100, $asset->width());
        self::assertSame(50, $asset->height());
    }

    public function testDispatchFailureLeavesPersistedUploadPendingForRecovery(): void
    {
        $contents = $this->pngContents();
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::once())->method('putPrivate');
        $storage->expects(self::never())->method('delete');

        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->expects(self::once())->method('save');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new RuntimeException('queue unavailable'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(
                self::stringContains('eligible for recovery'),
                self::callback(static fn(array $context): bool => isset($context['asset_id'], $context['exception_class'])),
            );

        $asset = (new ImageUploadService($storage, $repository, $bus, $logger))
            ->store($contents, 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');

        self::assertSame('pending', $asset->status()->value);
    }

    public function testFailedAssetPersistenceCleansUpOriginalObject(): void
    {
        $contents = $this->pngContents();
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::once())->method('putPrivate');
        $storage->expects(self::once())->method('delete');

        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->expects(self::once())
            ->method('save')
            ->willThrowException(new RuntimeException('database unavailable'));

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $service = new ImageUploadService(
            $storage,
            $repository,
            $bus,
            $this->createStub(LoggerInterface::class),
        );

        $this->expectException(RuntimeException::class);
        $service->store($contents, 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');
    }

    public function testRejectsUnsupportedContent(): void
    {
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::never())->method('putPrivate');
        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->expects(self::never())->method('save');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $service = new ImageUploadService($storage, $repository, $bus, $this->createStub(LoggerInterface::class));

        $this->expectException(\InvalidArgumentException::class);
        $service->store('not an image', 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');
    }

    private function pngContents(): string
    {
        $image = imagecreatetruecolor(100, 50);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        self::assertIsString($contents);

        return $contents;
    }
}
