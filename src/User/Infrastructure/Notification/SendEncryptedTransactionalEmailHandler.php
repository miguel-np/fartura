<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SendEncryptedTransactionalEmailHandler
{
    public function __construct(
        private TransactionalEmailPayloadCipher $cipher,
        private TransactionalMailer $mailer,
    ) {}

    public function __invoke(EncryptedTransactionalEmailMessage $message): void
    {
        $payload = $this->cipher->decrypt($message->nonce(), $message->ciphertext());

        $this->mailer->send(
            $payload['recipient'],
            $payload['subject'],
            $payload['body'],
        );
    }
}
