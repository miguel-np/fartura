<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Infrastructure\Persistence\Doctrine\DoctrineMediaAssetRepository;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class DoctrineMediaAssetRepositoryTest extends TestCase
{
    #[DataProvider('invalidClaimIds')]
    public function testMalformedClaimResultStopsTheTransaction(mixed $value): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([$value]);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation): mixed => $operation($connection));
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $this->expectException(UnexpectedValueException::class);
        (new DoctrineMediaAssetRepository($entityManager))->claimStalePendingIds(new DateTimeImmutable('-1 day'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidClaimIds(): iterable
    {
        yield 'integer' => [123];
        yield 'null' => [null];
        yield 'empty' => [''];
    }
}
