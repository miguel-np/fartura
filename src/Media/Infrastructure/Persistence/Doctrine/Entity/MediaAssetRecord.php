<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'media_asset')]
#[ORM\UniqueConstraint(name: 'uniq_media_asset_identity_owner', columns: ['id', 'uploader_id'])]
#[ORM\Index(name: 'idx_media_asset_uploader', columns: ['uploader_id'])]
#[ORM\Index(name: 'idx_media_asset_status_updated_id', columns: ['status', 'updated_at', 'id'])]
final class MediaAssetRecord
{
    /**
     * @param array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> $variants
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid', length: 36)]
        private readonly string $id,
        #[ORM\Column(name: 'uploader_id', type: 'guid', length: 36)]
        private readonly string $uploaderId,
        #[ORM\Column(name: 'original_path', type: 'string', length: 512)]
        private readonly string $originalPath,
        #[ORM\Column(name: 'mime_type', type: 'string', length: 64)]
        private readonly string $mimeType,
        #[ORM\Column(type: 'integer')]
        private readonly int $width,
        #[ORM\Column(type: 'integer')]
        private readonly int $height,
        #[ORM\Column(name: 'byte_size', type: 'integer')]
        private readonly int $bytes,
        #[ORM\Column(type: 'string', length: 20)]
        private string $status,
        #[ORM\Column(type: 'json')]
        private array $variants,
        #[ORM\Column(name: 'failure_reason', type: 'string', length: 2000, nullable: true)]
        private ?string $failureReason,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $updatedAt,
    ) {}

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
    public function status(): string
    {
        return $this->status;
    }
    /** @return array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> */
    public function variants(): array
    {
        return $this->variants;
    }
    public function failureReason(): ?string
    {
        return $this->failureReason;
    }
    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param array<string, array{path:string,width:int,height:int,bytes:int,mimeType:string}> $variants
     */
    public function replaceState(
        string $status,
        array $variants,
        ?string $failureReason,
        \DateTimeImmutable $updatedAt,
    ): void {
        $this->status = $status;
        $this->variants = $variants;
        $this->failureReason = $failureReason;
        $this->updatedAt = $updatedAt;
    }
}
