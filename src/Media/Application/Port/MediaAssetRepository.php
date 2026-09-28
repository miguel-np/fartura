<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Media\Domain\Model\MediaAsset;

interface MediaAssetRepository
{
    public function save(MediaAsset $asset): void;

    public function get(string $id): ?MediaAsset;
}
