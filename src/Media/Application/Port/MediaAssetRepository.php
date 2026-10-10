<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use DateTimeImmutable;

use App\Media\Domain\Model\MediaAsset;

interface MediaAssetRepository
{
    public function save(MediaAsset $asset): void;

    public function get(string $id): ?MediaAsset;

    /**
     * Atomically claim stale pending assets for recovery, ordered by age.
     * The returned IDs have their updated timestamp refreshed to avoid repeated dispatches.
     *
     * @return list<string>
     */
    public function claimStalePendingIds(DateTimeImmutable $cutoff, int $limit = 100): array;
}
