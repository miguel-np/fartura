<?php

declare(strict_types=1);

namespace App\Shared\Runtime;

final readonly class RuntimeProbeMessage
{
    public function __construct(public string $token) {}
}
