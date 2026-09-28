<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\ImageVariantGenerator;
use PHPUnit\Framework\TestCase;

final class ImageVariantGeneratorTest extends TestCase
{
    public function testGeneratesResponsiveWebpVariants(): void
    {
        $image = imagecreatetruecolor(1200, 600);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagejpeg($image, null, 90);
        $contents = ob_get_clean();
        imagedestroy($image);

        self::assertIsString($contents);

        $variants = (new ImageVariantGenerator())->generate('asset-123', $contents);

        self::assertSame(['thumb', 'medium', 'large'], array_keys($variants));
        self::assertSame(320, $variants['thumb']['width']);
        self::assertSame(160, $variants['thumb']['height']);
        self::assertSame(768, $variants['medium']['width']);
        self::assertSame(384, $variants['medium']['height']);
        self::assertSame(1200, $variants['large']['width']);
        self::assertSame(600, $variants['large']['height']);

        foreach ($variants as $variant) {
            self::assertSame('image/webp', $variant['mimeType']);
            self::assertStringStartsWith('recipes/variants/asset-123/', $variant['path']);
            self::assertGreaterThan(0, $variant['bytes']);
            self::assertNotEmpty($variant['contents']);
        }
    }
}
