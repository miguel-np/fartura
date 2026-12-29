<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

final readonly class CleanupResult
{
    public function __construct(public int $completed, public int $failed) {}
}
