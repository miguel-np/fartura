<?php

declare(strict_types=1);

namespace App\Media\Application;

use InvalidArgumentException;
use RuntimeException;

final class ImageVariantGenerator
{
    /** @var array<string,int> */
    private const TARGET_WIDTHS = [
        'thumb' => 320,
        'medium' => 768,
        'large' => 1600,
    ];

    /**
     * @return array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string,contents:string}>
     */
    public function generate(string $assetId, string $contents): array
    {
        $source = @imagecreatefromstring($contents);
        if (false === $source) {
            throw new InvalidArgumentException('Unable to decode source image.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $variants = [];

        try {
            foreach (self::TARGET_WIDTHS as $name => $maxWidth) {
                $targetWidth = min($width, $maxWidth);
                $targetHeight = max(1, (int) round($height * ($targetWidth / $width)));

                $target = imagecreatetruecolor($targetWidth, $targetHeight);
                if (false === $target) {
                    throw new RuntimeException('Unable to allocate image variant.');
                }

                imagealphablending($target, false);
                imagesavealpha($target, true);
                imagecopyresampled(
                    $target,
                    $source,
                    0,
                    0,
                    0,
                    0,
                    $targetWidth,
                    $targetHeight,
                    $width,
                    $height,
                );

                ob_start();
                $written = imagewebp($target, null, 82);
                $encoded = ob_get_clean();
                imagedestroy($target);

                if (!$written || false === $encoded || '' === $encoded) {
                    throw new RuntimeException('Unable to encode image variant.');
                }

                $variants[$name] = [
                    'path' => sprintf('recipes/variants/%s/%s.webp', $assetId, $name),
                    'width' => $targetWidth,
                    'height' => $targetHeight,
                    'bytes' => strlen($encoded),
                    'mimeType' => 'image/webp',
                    'contents' => $encoded,
                ];
            }
        } finally {
            imagedestroy($source);
        }

        return $variants;
    }
}
