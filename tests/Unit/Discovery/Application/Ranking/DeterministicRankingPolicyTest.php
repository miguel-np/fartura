<?php

declare(strict_types=1);

namespace App\Tests\Unit\Discovery\Application\Ranking;

use App\Discovery\Application\Ranking\DeterministicRankingPolicy;
use App\Discovery\Application\Ranking\RankingCandidate;
use App\Discovery\Application\Ranking\RankingProfile;
use App\Discovery\Application\Ranking\RankingSignal;
use PHPUnit\Framework\TestCase;

final class DeterministicRankingPolicyTest extends TestCase
{
    public function testSearchPrioritisesExactRelevanceOverPopularity(): void
    {
        $policy = new DeterministicRankingPolicy();

        $ranked = $policy->rank(
            [
                new RankingCandidate(
                    id: 'popular',
                    tieBreaker: 'Empanada de marisco',
                    signals: [
                        'text_relevance' => 0.75,
                        'locale_match' => 1.0,
                        'quality' => 0.6,
                        'popularity' => 1.0,
                        'favorites' => 1.0,
                        'freshness' => 0.5,
                        'interaction' => null,
                    ],
                ),
                new RankingCandidate(
                    id: 'exact',
                    tieBreaker: 'Empanada',
                    signals: [
                        'text_relevance' => 1.0,
                        'locale_match' => 1.0,
                        'quality' => 0.6,
                        'popularity' => 0.0,
                        'favorites' => 0.0,
                        'freshness' => 0.5,
                        'interaction' => null,
                    ],
                ),
            ],
            RankingProfile::Search,
        );

        self::assertSame(['exact', 'popular'], array_map(
            static fn(RankingCandidate $candidate): string => $candidate->id,
            $ranked,
        ));
    }

    public function testTiesAreResolvedDeterministically(): void
    {
        $policy = new DeterministicRankingPolicy();

        $ranked = $policy->rank(
            [
                new RankingCandidate('b', 'Migas', ['freshness' => 0.7]),
                new RankingCandidate('a', 'Arroz', ['freshness' => 0.7]),
                new RankingCandidate('c', 'Arroz', ['freshness' => 0.7]),
            ],
            RankingProfile::HomepageLatest,
        );

        self::assertSame(['a', 'c', 'b'], array_map(
            static fn(RankingCandidate $candidate): string => $candidate->id,
            $ranked,
        ));
    }

    public function testUnavailableSignalsAreIgnoredAndRemainingWeightsAreRenormalized(): void
    {
        $policy = new DeterministicRankingPolicy();

        $ranked = $policy->rank(
            [
                new RankingCandidate(
                    id: 'high',
                    tieBreaker: 'Arroz',
                    signals: [
                        'taxonomy_relation' => 1.0,
                        'context' => null,
                        'quality' => 0.5,
                    ],
                ),
                new RankingCandidate(
                    id: 'low',
                    tieBreaker: 'Fideos',
                    signals: [
                        'taxonomy_relation' => 0.0,
                        'context' => null,
                        'quality' => 0.5,
                    ],
                ),
            ],
            RankingProfile::Related,
        );

        self::assertSame('high', $ranked[0]->id);
    }

    public function testSignalsAreClampedToTheirDocumentedRange(): void
    {
        $candidate = new RankingCandidate(
            id: 'recipe',
            tieBreaker: 'Receta',
            signals: [
                'quality' => 3.0,
                'freshness' => -4.0,
            ],
        );

        self::assertSame(1.0, $candidate->signal(RankingSignal::Quality));
        self::assertSame(0.0, $candidate->signal(RankingSignal::Freshness));
    }
}
