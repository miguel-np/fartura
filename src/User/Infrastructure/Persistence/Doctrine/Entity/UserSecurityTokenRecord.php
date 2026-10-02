<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine\Entity;

use App\User\Domain\Model\UserSecurityTokenType;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_security_token')]
#[ORM\Index(name: 'idx_user_security_token_lookup', columns: ['token_type', 'token_hash'])]
#[ORM\Index(name: 'idx_user_security_token_user', columns: ['user_id', 'token_type'])]
#[ORM\UniqueConstraint(name: 'uniq_user_security_token_hash', columns: ['token_hash'])]
final class UserSecurityTokenRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID, length: 36)]
        private readonly string $id,
        #[ORM\ManyToOne(targetEntity: UserRecord::class)]
        #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private readonly UserRecord $user,
        #[ORM\Column(name: 'token_type', type: Types::STRING, length: 32)]
        private readonly string $type,
        #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64)]
        private readonly string $tokenHash,
        #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
        private readonly DateTimeImmutable $expiresAt,
        #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
        private readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?DateTimeImmutable $usedAt = null,
        #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?DateTimeImmutable $revokedAt = null,
    ) {}

    public function user(): UserRecord
    {
        return $this->user;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function tokenHash(): string
    {
        return $this->tokenHash;
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function usedAt(): ?DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function revokedAt(): ?DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function isUsableAt(DateTimeImmutable $now): bool
    {
        return null === $this->usedAt
            && null === $this->revokedAt
            && $this->expiresAt > $now;
    }

    public function markUsed(DateTimeImmutable $at): void
    {
        $this->usedAt = $at;
    }

    public function revoke(DateTimeImmutable $at): void
    {
        if (null === $this->usedAt) {
            $this->revokedAt = $at;
        }
    }
}
