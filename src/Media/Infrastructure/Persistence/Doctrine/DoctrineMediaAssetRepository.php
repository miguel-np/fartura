<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Persistence\Doctrine;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Domain\Model\MediaAsset;
use App\Media\Domain\Model\MediaAssetStatus;
use App\Media\Infrastructure\Persistence\Doctrine\Entity\MediaAssetRecord;
use Doctrine\ORM\EntityManagerInterface;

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
