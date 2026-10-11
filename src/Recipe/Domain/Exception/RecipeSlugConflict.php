<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Exception;

use InvalidArgumentException;

final class RecipeSlugConflict extends InvalidArgumentException
{
}
