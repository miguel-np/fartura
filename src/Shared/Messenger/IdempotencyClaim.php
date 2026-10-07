<?php

declare(strict_types=1);

namespace App\Shared\Messenger;

final readonly class IdempotencyClaim
{
    public function __construct(
        public string $correlationId,
        public string $attemptId,
        public int $attempt,
    ) {}
}
