<?php

declare(strict_types=1);

namespace App\Discovery\Application\Ranking;

final class DeterministicRankingPolicy implements RankingPolicy
{
    public function rank(array $candidates, RankingProfile $profile): array
    {
        if ([] === $candidates) {
            return [];
        }

        $weights = $profile->weights();

        /** @var list<array{candidate: RankingCandidate, score: float}> $scored */
        $scored = [];

        foreach ($candidates as $candidate) {
            $weightedScore = 0.0;
            $availableWeight = 0.0;

            foreach ($weights as $signal => $weight) {
                $value = $candidate->signal(RankingSignal::from($signal));

                if (null === $value) {
                    continue;
                }

                $weightedScore += $value * $weight;
                $availableWeight += $weight;
            }

            $score = 0.0 === $availableWeight ? 0.0 : $weightedScore / $availableWeight;
            $scored[] = [
                'candidate' => $candidate,
                'score' => $score,
            ];
        }

        usort(
            $scored,
            static function (array $left, array $right): int {
                $scoreComparison = $right['score'] <=> $left['score'];
                if (0 !== $scoreComparison) {
                    return $scoreComparison;
                }

                $tieBreakerComparison = strcmp(
                    $left['candidate']->tieBreaker,
                    $right['candidate']->tieBreaker,
                );
                if (0 !== $tieBreakerComparison) {
                    return $tieBreakerComparison;
                }

                return strcmp($left['candidate']->id, $right['candidate']->id);
            },
        );

        return array_map(
            static fn(array $entry): RankingCandidate => $entry['candidate'],
            $scored,
        );
    }
}
