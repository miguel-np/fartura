<?php

declare(strict_types=1);

namespace App\User\Application\Security;

final class TwoFactorSecretCipher
{
    public function __construct(private readonly string $appSecret)
    {
    }

    /** @return array{nonce:string,ciphertext:string} */
    public function encrypt(string $secret): array
    {
        $key = hash('sha256', $this->appSecret, true);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($secret, $nonce, $key);

        return [
            'nonce' => base64_encode($nonce),
            'ciphertext' => base64_encode($ciphertext),
        ];
    }

    public function decrypt(array $payload): string
    {
        $key = hash('sha256', $this->appSecret, true);
        $nonce = base64_decode((string) ($payload['nonce'] ?? ''), true);
        $ciphertext = base64_decode((string) ($payload['ciphertext'] ?? ''), true);

        if (false === $nonce || false === $ciphertext || SODIUM_CRYPTO_SECRETBOX_NONCEBYTES !== strlen($nonce)) {
            throw new \RuntimeException('Invalid encrypted 2FA secret.');
        }

        $secret = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);

        if (false === $secret) {
            throw new \RuntimeException('Unable to decrypt 2FA secret.');
        }

        return $secret;
    }
}
