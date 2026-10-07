<?php

declare(strict_types=1);

namespace App\\Shared\\Messenger;

interface IdempotentMessage
{
    /**
     * Stable business key identifying the logical operation.
     *
     * The key must be deterministic across retries and duplicate dispatches.
     */
    public function idempotencyKey(): string;
}
