<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Application;

use App\Discovery\Application\Ranking\DeterministicRankingPolicy;
use App\Recipe\Infrastructure\Persistence\Doctrine\DoctrineHomeDiscoveryQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class DiscoveryCacheTest extends TestCase
{
    public function testSeparatesLanguagesAndRebuildsAfterACommittedChange(): void
    {
        $database = $this->createMock(Connection::class);
        $database->method('fetchOne')->willReturn('a', 'a', 'a', 'b');
        $database->expects(self::exactly(3))->method('fetchAllAssociative')->willReturn([]);
        $query = new DoctrineHomeDiscoveryQuery($database, new DeterministicRankingPolicy(), new ArrayAdapter());

        $query->find('es');
        $query->find('es');
        $query->find('gl');
        $query->find('es');
    }

    public function testUncommittedReadsBypassTheCache(): void
    {
        $database = $this->createMock(Connection::class);
        $database->method('isTransactionActive')->willReturn(false, true, false);
        $database->expects(self::exactly(2))->method('fetchOne')->willReturn('same');
        $database->expects(self::exactly(2))->method('fetchAllAssociative')->willReturn([]);
        $query = new DoctrineHomeDiscoveryQuery($database, new DeterministicRankingPolicy(), new ArrayAdapter());

        $query->find('es');
        $query->find('es');
        $query->find('es');
    }

    public function testRelatedCardsShareTheRankingButExcludeTheCurrentRecipe(): void
    {
        $rows = [];
        foreach (['a', 'b', 'c', 'd'] as $id) {
            $rows[] = [
                'id' => $id,
                'title' => $id,
                'slug' => $id,
                'content_locale' => 'es',
                'locale_match' => 1,
                'quality_score' => 1,
                'popularity_score' => 0,
                'favorites_score' => 0,
                'publication_order_score' => 1,
                'rating_count' => 0,
                'average_rating' => null,
                'freshness_score' => null,
                'description' => null,
                'prep_minutes' => null,
                'cook_minutes' => null,
                'servings' => null,
                'difficulty' => null,
                'cover_media_id' => null,
            ];
        }
        $database = $this->createMock(Connection::class);
        $database->method('fetchOne')->willReturn('same');
        $database->expects(self::once())->method('fetchAllAssociative')->willReturn($rows);
        $query = new DoctrineHomeDiscoveryQuery($database, new DeterministicRankingPolicy(), new ArrayAdapter());

        self::assertSame(['b', 'c', 'd'], array_column($query->related('es', 'a'), 'id'));
        self::assertSame(['a', 'c', 'd'], array_column($query->related('es', 'b'), 'id'));
    }
}
