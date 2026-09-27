<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\GenerateImageVariantsHandler;
use App\Media\Application\GenerateImageVariantsMessage;
use App\Media\Application\ImageVariantGenerator;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Media\Domain\Model\MediaAsset;
use PHPUnit\Framework\TestCase;

final class GenerateImageVariantsHandlerTest extends TestCase
{
    public function testProcessingStoresVariantsAndMarksAssetReady(): void
    {
        $image = imagecreatetruecolor(640, 320);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagewebp($image, null, 85);
        $contents = ob_get_clean();
        imagedestroy($image);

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

        (new GenerateImageVariantsHandler($repository, $storage, new ImageVariantGenerator()))->__invoke(
            new GenerateImageVariantsMessage($asset->id()),
        );

        self::assertSame('ready', $asset->status()->value);
        self::assertCount(3, $asset->variants());
    }
}
