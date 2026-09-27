<?php

declare(strict_types=1);

namespace App\Media\Domain\Model;

use DateTimeImmutable;
use InvalidArgumentException;

final class MediaAsset
{
    /** @var array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> */
    private array $variants = [];

    private function __construct(
        private readonly string $id,
        private readonly string $uploaderId,
        private readonly string $originalPath,
        private readonly string $mimeType,
        private readonly int $width,
        private readonly int $height,
        private readonly int $bytes,
        private MediaAssetStatus $status,
        private ?string $failureReason,
        private DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {}

    public static function pending(
        string $id,
        string $uploaderId,
        string $originalPath,
        string $mimeType,
        int $width,
        int $height,
        int $bytes,
    ): self {
        if ($width < 1 || $height < 1 || $bytes < 1) {
            throw new InvalidArgumentException('Media metadata is invalid.');
        }

        return new self(
            $id,
            $uploaderId,
            $originalPath,
            $mimeType,
            $width,
            $height,
            $bytes,
            MediaAssetStatus::Pending,
            null,
            new DateTimeImmutable(),
            new DateTimeImmutable(),
        );
    }

    /**
     * @param array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> $variants
     */
    public static function reconstitute(
        string $id,
        string $uploaderId,
        string $originalPath,
        string $mimeType,
        int $width,
        int $height,
        int $bytes,
        MediaAssetStatus $status,
        array $variants,
        ?string $failureReason,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        $asset = new self(
            $id,
            $uploaderId,
            $originalPath,
            $mimeType,
            $width,
            $height,
            $bytes,
            $status,
            $failureReason,
            $createdAt,
            $updatedAt,
        );
        $asset->variants = $variants;

        return $asset;
    }

    public function markProcessing(): void
    {
        $this->status = MediaAssetStatus::Processing;
        $this->failureReason = null;
        $this->touch();
    }

    /**
     * @param array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> $variants
     */
    public function markReady(array $variants): void
    {
        if ([] === $variants) {
            throw new InvalidArgumentException('A ready media asset needs variants.');
        }

        $this->variants = $variants;
        $this->status = MediaAssetStatus::Ready;
        $this->failureReason = null;
        $this->touch();
    }

    public function markFailed(string $reason): void
    {
        $this->status = MediaAssetStatus::Failed;
        $this->failureReason = mb_substr(trim($reason), 0, 2000);
        $this->touch();
    }

    public function id(): string
    {
        return $this->id;
    }
    public function uploaderId(): string
    {
        return $this->uploaderId;
    }
    public function originalPath(): string
    {
        return $this->originalPath;
    }
    public function mimeType(): string
    {
        return $this->mimeType;
    }
    public function width(): int
    {
        return $this->width;
    }
    public function height(): int
    {
        return $this->height;
    }
    public function bytes(): int
    {
        return $this->bytes;
    }
    public function status(): MediaAssetStatus
    {
        return $this->status;
    }
    public function failureReason(): ?string
    {
        return $this->failureReason;
    }

    /** @return array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> */
    public function variants(): array
    {
        return $this->variants;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
