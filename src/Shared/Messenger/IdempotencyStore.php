<?php

declare(strict_types=1);

namespace App\Shared\Messenger;

interface IdempotencyStore
{
    public function claim(string $key, string $messageClass): ?IdempotencyClaim;

    public function complete(string $key): void;

    /**
     * Persist a safe diagnostic classification, never an exception message or arbitrary payload.
     */
    public function fail(string $key, string $safeReason): void;
}
