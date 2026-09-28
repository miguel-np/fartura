<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Application;

use App\User\Application\Security\TotpService;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    public function testRfc6238Sha1Vector(): void
    {
        $service = new TotpService();
        $secret = 'GEZDGNBVGY3TQOJQ' . 'GEZDGNBVGY3TQOJQ';

        self::assertSame('94287082', $this->rawCode($service, $secret, 59));
        self::assertSame('07081804', $this->rawCode($service, $secret, 1111111109));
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

    private function rawCode(TotpService $service, string $secret, int $timestamp): string
    {
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('base32Decode');
        $method->setAccessible(true);
        $binary = $method->invoke($service, $secret);
        $counter = intdiv($timestamp, 30);
        $packed = pack('N2', intdiv($counter, 0x100000000), $counter & 0xffffffff);
        $hash = hash_hmac('sha1', $packed, $binary, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = (
            ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff)
        ) % 100000000;

        return str_pad((string) $value, 8, '0', STR_PAD_LEFT);
    }
}
