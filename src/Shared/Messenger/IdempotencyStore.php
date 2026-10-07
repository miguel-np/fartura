<?php

declare(strict_types=1);

namespace App\Shared\Messenger;

interface IdempotencyStore
{
    public function claim(string $key, string $messageClass): ?IdempotencyClaim;

    public function complete(string $key): void;

    public function fail(string $key, string $reason): void;
}
