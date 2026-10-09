<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Infrastructure\Notification;

use App\User\Infrastructure\Notification\TransactionalEmailPayloadCipher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(TransactionalEmailPayloadCipher::class)]
final class TransactionalEmailPayloadCipherTest extends TestCase
{
    public function testPayloadCanBeEncryptedAndDecryptedWithoutPlaintextInEnvelope(): void
    {
        $cipher = new TransactionalEmailPayloadCipher('test-app-secret');
        $recipient = 'alice@example.test';
        $subject = 'Verify your account';
        $body = 'One-time token: secret-token-42';

        $encrypted = $cipher->encrypt($recipient, $subject, $body);
        $serializedPayload = json_encode($encrypted, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('nonce', $encrypted);
        self::assertArrayHasKey('ciphertext', $encrypted);
        self::assertStringNotContainsString($recipient, $serializedPayload);
        self::assertStringNotContainsString($subject, $serializedPayload);
        self::assertStringNotContainsString($body, $serializedPayload);
        self::assertSame([
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body,
        ], $cipher->decrypt($encrypted['nonce'], $encrypted['ciphertext']));
    }

    public function testTamperedCiphertextIsRejected(): void
    {
        $cipher = new TransactionalEmailPayloadCipher('test-app-secret');
        $encrypted = $cipher->encrypt('alice@example.test', 'Subject', 'Sensitive body');
        $rawCiphertext = base64_decode($encrypted['ciphertext'], true);
        self::assertIsString($rawCiphertext);
        $rawCiphertext[0] = chr(ord($rawCiphertext[0]) ^ 1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid encrypted transactional email payload.');

        $cipher->decrypt($encrypted['nonce'], base64_encode($rawCiphertext));
    }

    public function testDifferentSecretsCannotDecryptThePayload(): void
    {
        $encrypted = (new TransactionalEmailPayloadCipher('first-secret'))
            ->encrypt('alice@example.test', 'Subject', 'Sensitive body');

        $this->expectException(RuntimeException::class);

        (new TransactionalEmailPayloadCipher('second-secret'))
            ->decrypt($encrypted['nonce'], $encrypted['ciphertext']);
    }
}
