<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

final class DesignSystemContractTest extends TestCase
{
    public function testDesignSystemDefinesRequiredVisualTokensAndAliases(): void
    {
        $designSystem = file_get_contents(__DIR__ . '/../../../public/styles/design-system.css');
        self::assertIsString($designSystem);

        foreach ([
            '--ds-color-canvas:',
            '--ds-color-surface:',
            '--ds-color-primary:',
            '--ds-color-success-bg:',
            '--ds-color-warning-bg:',
            '--ds-color-error-bg:',
            '--ds-color-info-bg:',
            '--ds-font-body:',
            '--ds-font-display:',
            '--ds-space-md:',
            '--ds-radius-lg:',
            '--ds-shadow-md:',
            '--ds-control-height:',
            '--ds-motion-base-ms:',
            '--color-bg:var(--ds-color-canvas)',
            '--color-primary:var(--ds-color-primary)',
        ] as $token) {
            self::assertStringContainsString($token, $designSystem);
        }
    }

    public function testApplicationLoadsDesignSystemBeforeApplicationStyles(): void
    {
        $base = file_get_contents(__DIR__ . '/../../../templates/base.html.twig');
        self::assertIsString($base);

        $designSystemPosition = strpos($base, '/styles/design-system.css');
        $appPosition = strpos($base, '/styles/app.css');
        $premiumPosition = strpos($base, '/styles/premium.css');

        self::assertIsInt($designSystemPosition);
        self::assertIsInt($appPosition);
        self::assertIsInt($premiumPosition);
        self::assertLessThan($designSystemPosition, $appPosition);
        self::assertLessThan($appPosition, $premiumPosition);
    }
}
