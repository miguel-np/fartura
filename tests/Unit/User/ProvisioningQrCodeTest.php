<?php

declare(strict_types=1);

namespace App\Tests\Unit\User;

use App\User\Application\Security\TotpService;
use App\User\UI\Http\ProvisioningQrCode;
use PHPUnit\Framework\TestCase;

final class ProvisioningQrCodeTest extends TestCase
{
    public function testTheQrContainsOnlyModulesInsideAQuietZone(): void
    {
        $uri = (new TotpService())->provisioningUri('JBSWY3DPEHPK3PXP', 'fixture@example.test');
        $symbol = (new ProvisioningQrCode())->create($uri);

        self::assertNotNull($symbol);
        self::assertGreaterThanOrEqual(29, $symbol['size']);
        self::assertMatchesRegularExpression('/^(?:M[0-9]+ [0-9]+h1v1h-1z)+$/D', $symbol['path']);
        preg_match_all('/M([0-9]+) ([0-9]+)h1v1h-1z/', $symbol['path'], $modules, PREG_SET_ORDER);
        self::assertNotEmpty($modules);
        $x = array_map(static fn(array $module): int => (int) $module[1], $modules);
        $y = array_map(static fn(array $module): int => (int) $module[2], $modules);
        self::assertGreaterThanOrEqual(4, min($x));
        self::assertLessThan($symbol['size'] - 4, max($x));
        self::assertGreaterThanOrEqual(4, min($y));
        self::assertLessThan($symbol['size'] - 4, max($y));
    }

    public function testUnsupportedAndOversizedPayloadsKeepManualSetupAvailable(): void
    {
        $qr = new ProvisioningQrCode();

        self::assertNull($qr->create('https://example.test/'));
        self::assertNull($qr->create('otpauth://totp/' . str_repeat('a', 1024)));
    }
}
