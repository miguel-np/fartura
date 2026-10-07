<?php

declare(strict_types=1);

namespace App\Discovery\Application\Ranking;

final readonly class RankingCandidate
{
    /**
     * @param array<string, float|null> $signals
     */
    public function __construct(
        public string $id,
        public string $tieBreaker,
        public array $signals,
    ) {}

    public function signal(RankingSignal $signal): ?float
    {
        $value = $this->signals[$signal->value] ?? null;

        if (null === $value) {
            return null;
        }

        return max(0.0, min(1.0, $value));
    }
}
