<?php

declare(strict_types=1);

namespace App\User\Application\Security;

final class TotpService
{
    private const int PERIOD = 30;
    private const int DIGITS = 6;

    public function generateSecret(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bytes = random_bytes(20);
        $buffer = 0;
        $bits = 0;
        $secret = '';

        foreach (str_split($bytes) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $secret .= $alphabet[($buffer >> $bits) & 31];
            }
        }

        return $secret;
    }

    public function provisioningUri(string $secret, string $email, string $issuer = 'Fartura'): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($email),
            $secret,
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD,
        );
    }

    public function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        $code = preg_replace('/\D+/', '', $code) ?? '';

        if (self::DIGITS !== strlen($code)) {
            return false;
        }

        $counter = intdiv($timestamp ?? time(), self::PERIOD);

        for ($offset = -1; $offset <= 1; ++$offset) {
            $candidate = $counter + $offset;

            if ($candidate < 0) {
                continue;
            }

            if (hash_equals($this->code($secret, $candidate), $code)) {
                return true;
            }
        }

        return false;
    }

    public function code(string $secret, int $counter): string
    {
        if ($counter < 0) {
            throw new \InvalidArgumentException('TOTP counter cannot be negative.');
        }

        $binary = $this->base32Decode($secret);
        $packed = pack('N2', intdiv($counter, 0x100000000), $counter & 0xffffffff);
        $hash = hash_hmac('sha1', $packed, $binary, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = (
            ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff)
        ) % 1000000;

        return str_pad((string) $value, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $value): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $value = strtoupper($value);
        $buffer = 0;
        $bits = 0;
        $output = '';

        for ($i = 0, $length = strlen($value); $i < $length; ++$i) {
            if ('=' === $value[$i]) {
                break;
            }

            $position = strpos($alphabet, $value[$i]);

            if (false === $position) {
                throw new \InvalidArgumentException('Invalid TOTP secret.');
            }

            $buffer = ($buffer << 5) | $position;
            $bits += 5;

            if ($bits >= 8) {
                $bits -= 8;
                $output .= chr(($buffer >> $bits) & 0xff);
            }
        }

        return $output;
    }
}
