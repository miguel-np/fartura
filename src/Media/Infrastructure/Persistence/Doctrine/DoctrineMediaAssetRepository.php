<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Persistence\Doctrine;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Domain\Model\MediaAsset;
use App\Media\Domain\Model\MediaAssetStatus;
use App\Media\Infrastructure\Persistence\Doctrine\Entity\MediaAssetRecord;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use UnexpectedValueException;

final readonly class DoctrineMediaAssetRepository implements MediaAssetRepository
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function save(MediaAsset $asset): void
    {
        $record = $this->entityManager->getRepository(MediaAssetRecord::class)->find($asset->id());

        if (!$record instanceof MediaAssetRecord) {
            $record = new MediaAssetRecord(
                $asset->id(),
                $asset->uploaderId(),
                $asset->originalPath(),
                $asset->mimeType(),
                $asset->width(),
                $asset->height(),
                $asset->bytes(),
                $asset->status()->value,
                $asset->variants(),
                $asset->failureReason(),
                $asset->createdAt(),
                $asset->updatedAt(),
            );
            $this->entityManager->persist($record);
        } else {
            $record->replaceState(
                $asset->status()->value,
                $asset->variants(),
                $asset->failureReason(),
                $asset->updatedAt(),
            );
        }

        $this->entityManager->flush();
    }

    public function claimStalePendingIds(\DateTimeImmutable $cutoff, int $limit = 100): array
    {
        $connection = $this->entityManager->getConnection();
        $limit = max(1, min($limit, 500));

        return $connection->transactional(static function () use ($connection, $cutoff, $limit): array {
            $ids = $connection->fetchFirstColumn(<<<'SQL'
                WITH stale_assets AS (
                    SELECT id
                    FROM media_asset
                    WHERE status = :status AND updated_at < :cutoff
                    ORDER BY updated_at ASC, id ASC
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE media_asset AS asset
                SET updated_at = CURRENT_TIMESTAMP
                FROM stale_assets
                WHERE asset.id = stale_assets.id
                RETURNING asset.id
            SQL, [
                'status' => MediaAssetStatus::Pending->value,
                'cutoff' => $cutoff,
                'limit' => $limit,
            ], [
                'cutoff' => Types::DATETIME_IMMUTABLE,
                'limit' => ParameterType::INTEGER,
            ]);

            return array_map(static function (mixed $id): string {
                if (!is_string($id) || '' === $id) {
                    throw new UnexpectedValueException('Invalid claimed media asset identifier.');
                }

                return $id;
            }, $ids);
        });
    }

    public function get(string $id): ?MediaAsset
    {
        $record = $this->entityManager->getRepository(MediaAssetRecord::class)->find($id);
        if (!$record instanceof MediaAssetRecord) {
            return null;
        }

        return MediaAsset::reconstitute(
            $record->id(),
            $record->uploaderId(),
            $record->originalPath(),
            $record->mimeType(),
            $record->width(),
            $record->height(),
            $record->bytes(),
            MediaAssetStatus::from($record->status()),
            $record->variants(),
            $record->failureReason(),
            $record->createdAt(),
            $record->updatedAt(),
        );
    }
}
