<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use App\User\Application\Notification\Mailer;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

final readonly class AsyncTransactionalMailer implements Mailer
{
    public function __construct(
        private MessageBusInterface $bus,
        private TransactionalEmailPayloadCipher $cipher,
        private LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private string $appSecret,
    ) {}

    public function send(string $recipient, string $subject, string $body): void
    {
        $recipientHash = hash_hmac('sha256', strtolower(trim($recipient)), $this->appSecret);

        try {
            $payload = $this->cipher->encrypt($recipient, $subject, $body);
            $idempotencyPayload = json_encode([
                'recipient' => strtolower(trim($recipient)),
                'subject' => $subject,
                'body' => $body,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $idempotencyKey = hash_hmac('sha256', $idempotencyPayload, $this->appSecret);

            $this->bus->dispatch(new EncryptedTransactionalEmailMessage(
                $idempotencyKey,
                $payload['nonce'],
                $payload['ciphertext'],
            ));

            $this->logger->info('Transactional email queued.', [
                'recipient_hash' => $recipientHash,
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (Throwable $exception) {
            $this->logger->error('Transactional email queueing failed.', [
                'recipient_hash' => $recipientHash,
                'exception_class' => $exception::class,
            ]);

            throw new RuntimeException('Unable to queue transactional email.');
        }
    }
}
