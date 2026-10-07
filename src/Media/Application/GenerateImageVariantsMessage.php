<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Shared\Messenger\IdempotentMessage;

final readonly class GenerateImageVariantsMessage implements IdempotentMessage
{
    public function __construct(public string $assetId) {}

    public function idempotencyKey(): string
    {
        return $this->assetId;
    }
}
