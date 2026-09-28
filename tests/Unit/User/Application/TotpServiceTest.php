<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Application;

use App\User\Application\Security\TotpService;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    public function testKnownRfc6238Vector(): void
    {
        $service = new TotpService();

        self::assertSame('94287082', $this->hotp($service, '12345678901234567890', 0));
    }

    private function hotp(TotpService $service, string $secret, int $counter): string
    {
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('base32Decode');
        $decoded = $method->invoke($service, $this->base32Encode($secret));
        $hash = hash_hmac('sha1', pack('N2', 0, $counter), $decoded, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = (((ord($hash[$offset]) & 0x7f) << 24) | ((ord($hash[$offset + 1]) & 0xff) << 16) | ((ord($hash[$offset + 2]) & 0xff) << 8) | (ord($hash[$offset + 3]) & 0xff)) % 100000000;

        return str_pad((string) $value, 8, '0', STR_PAD_LEFT);
    }

    private function base32Encode(string $value): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $output = '';

        foreach (str_split($value) as $char) {
            $buffer = ($buffer << 8) | ord($char);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $output .= $alphabet[($buffer >> $bits) & 31];
            }
        }

        if ($bits > 0) {
            $output .= $alphabet[($buffer << (5 - $bits)) & 31];
        }

        return $output;
    }
}
