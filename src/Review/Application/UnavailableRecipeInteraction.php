<?php

declare(strict_types=1);

namespace App\Review\Application;

use InvalidArgumentException;

final class UnavailableRecipeInteraction extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Recipe is not available.');
    }
}
