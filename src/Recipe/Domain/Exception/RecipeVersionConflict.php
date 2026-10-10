<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Exception;

use RuntimeException;

final class RecipeVersionConflict extends RuntimeException
{
    public function __construct(public readonly int $currentVersion)
    {
        parent::__construct('The recipe changed while it was being edited.');
    }
}
