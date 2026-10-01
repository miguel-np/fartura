<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Application;

use App\User\Application\Security\TotpService;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    public function testTotpCodeIsDeterministicForKnownInput(): void
    {
        $service = new TotpService();
        $secret = str_repeat('A', 32);

        self::assertSame('812658', $service->code($secret, intdiv(59, 30)));
        self::assertSame('743009', $service->code($secret, intdiv(1111111109, 30)));
    }

    public function testVerifyAcceptsCurrentTimeStepAndRejectsInvalidCode(): void
    {
        $service = new TotpService();
        $secret = $service->generateSecret();
        $timestamp = 1_000_000_000;
        $code = $service->code($secret, intdiv($timestamp, 30));

        self::assertTrue($service->verify($secret, $code, $timestamp));
        self::assertFalse($service->verify($secret, '000000', $timestamp));
    }

    public function testGeneratedSecretContainsTwentyBytesOfBase32Data(): void
    {
        $service = new TotpService();
        $secret = $service->generateSecret();

        self::assertSame(32, strlen($secret));
        self::assertMatchesRegularExpression('/^[A-Z2-7]+$/', $secret);
    }
}
