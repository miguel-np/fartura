<?php

declare(strict_types=1);

namespace App\Recipe\Application;

/** Current and staged media identifiers, independent of recipe content versions. */
final readonly class RecipeCoverSelection
{
    public function __construct(public ?string $currentId, public ?string $pendingId) {}
}
