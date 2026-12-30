<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\ImageVariantGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageVariantGeneratorTest extends TestCase
{
    /** @return iterable<array{int,int,int,list<int>}> */
    public static function exifOrientations(): iterable
    {
        yield 'normal' => [1, 80, 40, [0, 1, 2, 3]];
        yield 'mirror horizontal' => [2, 80, 40, [1, 0, 3, 2]];
        yield 'rotate 180' => [3, 80, 40, [3, 2, 1, 0]];
        yield 'mirror vertical' => [4, 80, 40, [2, 3, 0, 1]];
        yield 'transpose' => [5, 40, 80, [0, 2, 1, 3]];
        yield 'rotate clockwise' => [6, 40, 80, [2, 0, 3, 1]];
        yield 'transverse' => [7, 40, 80, [3, 1, 2, 0]];
        yield 'rotate counterclockwise' => [8, 40, 80, [1, 3, 0, 2]];
    }

    /** @param list<int> $expectedCorners */
    #[DataProvider('exifOrientations')]
    public function testExifOrientationIsNormalizedBeforeGeneratingWebp(int $orientation, int $width, int $height, array $expectedCorners): void
    {
        // Four synthetic color blocks make rotations and reflections independently observable.
        $palette = [0xE02020, 0x20D020, 0x2020E0, 0xE0D020];
        $image = imagecreatetruecolor(80, 40);
        foreach ($palette as $index => $color) {
            $left = ($index % 2) * 40;
            $top = intdiv($index, 2) * 20;
            imagefilledrectangle($image, $left, $top, $left + 39, $top + 19, $color);
        }
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = ob_get_clean();
        unset($image);
        self::assertIsString($jpeg);
        // Add a minimal, well-formed EXIF APP1 orientation tag to the generated JPEG.
        $exif = "Exif\0\0II" . pack('vVv', 42, 8, 1) . pack('vvVv', 0x0112, 3, 1, $orientation) . "\0\0" . pack('V', 0);
        $contents = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

        $variant = (new ImageVariantGenerator())->generate('oriented', $contents)['large'];
        self::assertSame([$width, $height], [$variant['width'], $variant['height']]);
        $decoded = imagecreatefromstring($variant['contents']);
        self::assertNotFalse($decoded);
        $corners = [];
        foreach ([[intdiv($width, 4), intdiv($height, 4)], [intdiv(3 * $width, 4), intdiv($height, 4)], [intdiv($width, 4), intdiv(3 * $height, 4)], [intdiv(3 * $width, 4), intdiv(3 * $height, 4)]] as [$x, $y]) {
            $pixel = imagecolorat($decoded, $x, $y);
            self::assertIsInt($pixel);
            $distances = array_map(static function (int $color) use ($pixel): int {
                return ((($pixel >> 16) & 255) - (($color >> 16) & 255)) ** 2 + ((($pixel >> 8) & 255) - (($color >> 8) & 255)) ** 2 + (($pixel & 255) - ($color & 255)) ** 2;
            }, $palette);
            $corners[] = (int) array_search(min($distances), $distances, true);
        }
        self::assertSame($expectedCorners, $corners);
    }

    public function testPortraitVariantsAreBoundedOnBothAxes(): void
    {
        $image = imagecreatetruecolor(400, 3200);
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        unset($image);
        self::assertIsString($contents);
        $variants = (new ImageVariantGenerator())->generate('portrait', $contents);
        self::assertSame([40, 320], [$variants['thumb']['width'], $variants['thumb']['height']]);
        self::assertSame([96, 768], [$variants['medium']['width'], $variants['medium']['height']]);
        self::assertSame([200, 1600], [$variants['large']['width'], $variants['large']['height']]);
    }

    public function testOversizedPixelHeaderIsRejectedBeforeImageDecoding(): void
    {
        $header = pack('NNCCCCC', 5000, 5000, 8, 2, 0, 0, 0);
        // No pixel data: dimensions must be rejected before attempting to decode.
        $contents = "\x89PNG\r\n\x1a\n" . pack('N', strlen($header)) . 'IHDR' . $header . pack('N', crc32('IHDR' . $header));
        self::assertSame([5000, 5000], array_slice(getimagesizefromstring($contents), 0, 2));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Image exceeds the 16 megapixel limit.');
        (new ImageVariantGenerator())->generate('oversized', $contents);
    }

    public function testGeneratesResponsiveWebpVariants(): void
    {
        $image = imagecreatetruecolor(1200, 600);
        imagefill($image, 0, 0, 0xFFFFFF);
        ob_start();
        imagejpeg($image, null, 90);
        $contents = ob_get_clean();
        unset($image);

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
