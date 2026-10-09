<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use App\Shared\Messenger\IdempotentMessage;

final readonly class EncryptedTransactionalEmailMessage implements IdempotentMessage
{
    public function __construct(
        private string $key,
        private string $nonce,
        private string $ciphertext,
    ) {}

    public function idempotencyKey(): string
    {
        return $this->key;
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    public function ciphertext(): string
    {
        return $this->ciphertext;
    }
}
