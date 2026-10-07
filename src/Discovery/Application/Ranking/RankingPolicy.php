<?php

declare(strict_types=1);

namespace App\Discovery\Application\Ranking;

interface RankingPolicy
{
    /**
     * @param list<RankingCandidate> $candidates
     *
     * @return list<RankingCandidate>
     */
    public function rank(array $candidates, RankingProfile $profile): array;
}
