<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Infrastructure\Notification;

use App\User\Infrastructure\Notification\AsyncTransactionalMailer;
use App\User\Infrastructure\Notification\EncryptedTransactionalEmailMessage;
use App\User\Infrastructure\Notification\TransactionalEmailPayloadCipher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(AsyncTransactionalMailer::class)]
final class AsyncTransactionalMailerTest extends TestCase
{
    public function testDispatchesEncryptedMessagesWithStableContentDerivedIdempotencyKeys(): void
    {
        $cipher = new TransactionalEmailPayloadCipher('test-app-secret');
        $bus = $this->createMock(MessageBusInterface::class);
        $mailer = new AsyncTransactionalMailer($bus, $cipher, new \Psr\Log\NullLogger(), 'test-app-secret');

        $recipient = 'alice@example.test';
        $subject = 'Reset password';
        $body = 'One-time URL with token=secret-token-42';
        $keys = [];
        $seenBodies = [];

        $bus->expects(self::exactly(3))
            ->method('dispatch')
            ->with(self::callback(function (object $message) use ($cipher, $recipient, $subject, &$keys, &$seenBodies): bool {
                self::assertInstanceOf(EncryptedTransactionalEmailMessage::class, $message);
                $serialized = serialize($message);
                self::assertStringNotContainsString($recipient, $serialized);
                self::assertStringNotContainsString($subject, $serialized);

                $restored = unserialize($serialized, ['allowed_classes' => true]);
                self::assertInstanceOf(EncryptedTransactionalEmailMessage::class, $restored);
                self::assertSame($message->idempotencyKey(), $restored->idempotencyKey());
                $plaintext = $cipher->decrypt($restored->nonce(), $restored->ciphertext());
                self::assertSame($recipient, $plaintext['recipient']);
                self::assertSame($subject, $plaintext['subject']);
                self::assertStringNotContainsString($plaintext['body'], $serialized);
                $seenBodies[] = $plaintext['body'];
                $keys[] = $message->idempotencyKey();

                return true;
            }))
            ->willReturnCallback(static fn(object $message, array $stamps = []): Envelope => new Envelope($message, $stamps));

        $mailer->send($recipient, $subject, $body);
        $mailer->send($recipient, $subject, $body);
        $mailer->send($recipient, $subject, $body . ' refreshed');

        self::assertSame([$body, $body, $body . ' refreshed'], $seenBodies);
        self::assertSame($keys[0], $keys[1], 'Identical logical emails should have the same idempotency key.');
        self::assertNotSame($keys[0], $keys[2], 'An updated token-bearing email must have a different idempotency key.');
    }

    public function testQueueFailureIsWrappedWithoutLeakingTheOriginalExceptionMessage(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('Transactional email queueing failed.', self::callback(static function (array $context): bool {
                self::assertArrayHasKey('recipient_hash', $context);
                self::assertArrayHasKey('exception_class', $context);
                self::assertArrayNotHasKey('exception', $context);
                self::assertArrayNotHasKey('recipient', $context);
                self::assertArrayNotHasKey('body', $context);

                return true;
            }));

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willThrowException(new RuntimeException('secret-token-42 alice@example.test'));

        $mailer = new AsyncTransactionalMailer(
            $bus,
            new TransactionalEmailPayloadCipher('test-app-secret'),
            $logger,
            'test-app-secret',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to queue transactional email.');

        $mailer->send('alice@example.test', 'Subject', 'secret-token-42');
    }
}
