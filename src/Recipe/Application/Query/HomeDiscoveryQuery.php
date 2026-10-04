<?php

declare(strict_types=1);

namespace App\Recipe\Application\Query;

use App\Recipe\Application\ReadModel\HomeDiscovery;

interface HomeDiscoveryQuery
{
    public function find(string $locale): HomeDiscovery;
}
