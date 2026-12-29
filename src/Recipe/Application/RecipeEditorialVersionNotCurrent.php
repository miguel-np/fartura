<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use InvalidArgumentException;

final class RecipeEditorialVersionNotCurrent extends InvalidArgumentException {}
