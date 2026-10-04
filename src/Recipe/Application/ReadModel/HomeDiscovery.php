<?php

declare(strict_types=1);

namespace App\Recipe\Application\ReadModel;

final readonly class HomeDiscovery
{
    /**
     * @param list<HomeRecipeCard> $latest
     * @param list<HomeRecipeCard> $topRated
     * @param list<HomeRecipeCard> $different
     */
    public function __construct(
        public array $latest,
        public array $topRated,
        public array $different,
    ) {}
}
