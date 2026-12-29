<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\GenerateImageVariantsHandler;
use App\Media\Application\GenerateImageVariantsMessage;
use App\Media\Application\ImageVariantGenerator;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Media\Domain\Model\MediaAsset;
use App\Shared\Security\AccountActivityLock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GenerateImageVariantsHandlerTest extends TestCase
{
    public function testProcessingStoresVariantsAndMarksAssetReady(): void
    {
        $image = imagecreatetruecolor(640, 320);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagewebp($image, null, 85);
        $contents = ob_get_clean();
        unset($image);

        self::assertIsString($contents);

        $asset = MediaAsset::pending(
            'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa',
            'bbbbbbbb-bbbb-7bbb-8bbb-bbbbbbbbbbbb',
            'recipes/original/asset.webp',
            'image/webp',
            640,
            320,
            strlen($contents),
        );

        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->method('get')->willReturn($asset);
        $repository->expects(self::exactly(2))->method('save');

        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::once())->method('get')->with('recipes/original/asset.webp')->willReturn($contents);
        $storage->expects(self::exactly(3))->method('putPrivate');

        (new GenerateImageVariantsHandler($repository, $storage, new ImageVariantGenerator(), $this->activeLock()))->__invoke(
            new GenerateImageVariantsMessage($asset->id()),
        );

        self::assertSame('ready', $asset->status()->value);
        self::assertCount(3, $asset->variants());
    }

    public function testRetryAfterPartialFailureReprocessesDeterministicVariantPaths(): void
    {
        $image = imagecreatetruecolor(640, 320);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagewebp($image, null, 85);
        $contents = ob_get_clean();
        unset($image);

        self::assertIsString($contents);

        $asset = MediaAsset::pending(
            'cccccccc-cccc-7ccc-8ccc-cccccccccccc',
            'dddddddd-dddd-7ddd-8ddd-dddddddddddd',
            'recipes/original/retry.webp',
            'image/webp',
            640,
            320,
            strlen($contents),
        );

        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->method('get')->willReturn($asset);
        $repository->expects(self::exactly(4))->method('save');

        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::exactly(2))->method('get')->willReturn($contents);

        $putCalls = 0;
        $paths = [];
        $storage->expects(self::exactly(5))
            ->method('putPrivate')
            ->willReturnCallback(
                function (string $path, string $contents, string $mimeType) use (&$putCalls, &$paths): void {
                    ++$putCalls;
                    $paths[] = $path;

                    if (2 === $putCalls) {
                        throw new RuntimeException('temporary object-storage failure');
                    }
                },
            );

        $handler = new GenerateImageVariantsHandler($repository, $storage, new ImageVariantGenerator(), $this->activeLock());

        try {
            $handler->__invoke(new GenerateImageVariantsMessage($asset->id()));
            self::fail('The first processing attempt must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('temporary object-storage failure', $exception->getMessage());
        }

        $handler->__invoke(new GenerateImageVariantsMessage($asset->id()));

        self::assertSame('ready', $asset->status()->value);
        self::assertCount(3, $asset->variants());
        self::assertSame(
            [
                'recipes/variants/cccccccc-cccc-7ccc-8ccc-cccccccccccc/thumb.webp',
                'recipes/variants/cccccccc-cccc-7ccc-8ccc-cccccccccccc/medium.webp',
                'recipes/variants/cccccccc-cccc-7ccc-8ccc-cccccccccccc/thumb.webp',
                'recipes/variants/cccccccc-cccc-7ccc-8ccc-cccccccccccc/medium.webp',
                'recipes/variants/cccccccc-cccc-7ccc-8ccc-cccccccccccc/large.webp',
            ],
            $paths,
        );
        self::assertSame($paths[0], $paths[2]);
        self::assertSame($paths[1], $paths[3]);
    }

    public function testAlreadyReadyAssetIsANoOpForDuplicateDelivery(): void
    {
        $asset = MediaAsset::reconstitute(
            'eeeeeeee-eeee-7eee-8eee-eeeeeeeeeeee',
            'ffffffff-ffff-7fff-8fff-ffffffffffff',
            'recipes/original/ready.webp',
            'image/webp',
            640,
            320,
            10,
            \App\Media\Domain\Model\MediaAssetStatus::Ready,
            [
                'thumb' => [
                    'path' => 'recipes/variants/eeeeeeee-eeee-7eee-8eee-eeeeeeeeeeee/thumb.webp',
                    'width' => 320,
                    'height' => 160,
                    'bytes' => 10,
                    'mimeType' => 'image/webp',
                ],
            ],
            null,
            new \DateTimeImmutable(),
            new \DateTimeImmutable(),
        );

        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->method('get')->willReturn($asset);
        $repository->expects(self::never())->method('save');

        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::never())->method('get');
        $storage->expects(self::never())->method('putPrivate');

        (new GenerateImageVariantsHandler($repository, $storage, new ImageVariantGenerator(), $this->activeLock()))->__invoke(
            new GenerateImageVariantsMessage($asset->id()),
        );

        self::assertSame('ready', $asset->status()->value);
    }

    public function testClosedAccountCannotRegenerateMediaFromAStaleMessage(): void
    {
        $asset = MediaAsset::pending('aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa', 'bbbbbbbb-bbbb-7bbb-8bbb-bbbbbbbbbbbb', 'recipes/original/asset.webp', 'image/webp', 8, 8, 32);
        $storage = $this->createMock(ObjectStorage::class);
        $storage->expects(self::never())->method('get');
        $storage->expects(self::never())->method('putPrivate');
        $repository = $this->createMock(MediaAssetRepository::class);
        $repository->method('get')->willReturn($asset);
        $repository->expects(self::never())->method('save');
        $accounts = $this->createStub(AccountActivityLock::class);
        $accounts->method('whileActive')->willReturn(null);

        (new GenerateImageVariantsHandler($repository, $storage, new ImageVariantGenerator(), $accounts))->__invoke(new GenerateImageVariantsMessage($asset->id()));

        self::assertSame('pending', $asset->status()->value);
    }


    private function activeLock(): AccountActivityLock
    {
        $accounts = $this->createStub(AccountActivityLock::class);
        $accounts->method('whileActive')->willReturnCallback(static fn(string $id, callable $work): mixed => $work());

        return $accounts;
    }

}
