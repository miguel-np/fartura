<?php

declare(strict_types=1);

namespace App\Shared\Application;

interface ProductEventRecorder
{
    /** @param array<string, mixed> $properties */
    public function record(string $eventName, string $sessionId, ?string $userId, array $properties): void;
}
