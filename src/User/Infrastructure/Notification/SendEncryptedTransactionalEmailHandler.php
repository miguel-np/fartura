<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use App\User\Application\Notification\Mailer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SendEncryptedTransactionalEmailHandler
{
    public function __construct(
        private TransactionalEmailPayloadCipher $cipher,
        #[Autowire(service: TransactionalMailer::class)]
        private Mailer $mailer,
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
