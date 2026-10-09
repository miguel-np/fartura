<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use JsonException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class TransactionalEmailPayloadCipher
{
    private string $key;

    public function __construct(#[Autowire('%kernel.secret%')] string $appSecret)
    {
        $this->key = hash('sha256', $appSecret, true);
    }

    /** @return array{nonce:string,ciphertext:string} */
    public function encrypt(string $recipient, string $subject, string $body): array
    {
        $plaintext = json_encode([
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return [
            'nonce' => base64_encode($nonce),
            'ciphertext' => base64_encode(sodium_crypto_secretbox($plaintext, $nonce, $this->key)),
        ];
    }

    /** @return array{recipient:string,subject:string,body:string} */
    public function decrypt(string $encodedNonce, string $encodedCiphertext): array
    {
        $nonce = base64_decode($encodedNonce, true);
        $ciphertext = base64_decode($encodedCiphertext, true);

        if (
            false === $nonce
            || false === $ciphertext
            || SODIUM_CRYPTO_SECRETBOX_NONCEBYTES !== strlen($nonce)
        ) {
            throw new RuntimeException('Invalid encrypted transactional email payload.');
        }

        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->key);
        if (false === $plaintext) {
            throw new RuntimeException('Invalid encrypted transactional email payload.');
        }

        try {
            $payload = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid encrypted transactional email payload.');
        }

        if (
            !is_array($payload)
            || !isset($payload['recipient'], $payload['subject'], $payload['body'])
            || !is_string($payload['recipient'])
            || !is_string($payload['subject'])
            || !is_string($payload['body'])
            || '' === trim($payload['recipient'])
        ) {
            throw new RuntimeException('Invalid encrypted transactional email payload.');
        }

        return [
            'recipient' => $payload['recipient'],
            'subject' => $payload['subject'],
            'body' => $payload['body'],
        ];
    }
}
