<?php

declare(strict_types=1);

namespace App\Media\Application;

final readonly class GenerateImageVariantsMessage
{
    public function __construct(public string $assetId) {}
}
