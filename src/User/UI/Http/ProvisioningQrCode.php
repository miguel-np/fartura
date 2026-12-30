<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Exception\WriterException;

final class ProvisioningQrCode
{
    /** @return array{size: int, path: string}|null */
    public function create(#[\SensitiveParameter] string $uri): ?array
    {
        if (!str_starts_with($uri, 'otpauth://totp/') || strlen($uri) > 1024) {
            return null;
        }

        try {
            // The provisioning URI is percent-encoded ASCII; no ECI marker is required.
            $matrix = Encoder::encode($uri, ErrorCorrectionLevel::M())->getMatrix();
        } catch (WriterException) {
            return null;
        }

        // Four white modules around all sides are required for a scannable symbol.
        $margin = 4;
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); ++$y) {
            for ($x = 0; $x < $matrix->getWidth(); ++$x) {
                if (1 === $matrix->get($x, $y)) {
                    $path .= sprintf('M%d %dh1v1h-1z', $x + $margin, $y + $margin);
                }
            }
        }

        return ['size' => $matrix->getWidth() + 2 * $margin, 'path' => $path];
    }
}
