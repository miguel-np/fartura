<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserSecurityTokenRecord;
use App\User\Infrastructure\Persistence\Doctrine\UserSecurityTokenRepository;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class UserSecurityTokenService
{
    public function __construct(
        private readonly UserSecurityTokenRepository $tokens,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function issue(UserRecord $user, UserSecurityTokenType $type, DateInterval $ttl): string
    {
        $now = new DateTimeImmutable();
        $this->tokens->revokeActive($user, $type, $now);

        $rawToken = bin2hex(random_bytes(32));
        $token = new UserSecurityTokenRecord(
            Uuid::v7()->toRfc4122(),
            $user,
            $type->value,
            hash('sha256', $rawToken),
            $now->add($ttl),
            $now,
        );

        $this->tokens->save($token);
        $this->entityManager->flush();

        return $rawToken;
    }

    public function findUser(UserSecurityTokenType $type, string $rawToken): ?UserRecord
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken)) {
            return null;
        }

        $token = $this->tokens->findUsable($type, hash('sha256', $rawToken), new DateTimeImmutable());

        return $token?->user();
    }

    public function isUsable(UserSecurityTokenType $type, string $rawToken): bool
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken)) {
            return false;
        }

        $token = $this->tokens->findUsable($type, hash('sha256', $rawToken), new DateTimeImmutable());

        return null !== $token && $token->isUsableAt(new DateTimeImmutable());
    }

    /**
     * Execute the mutation and token consumption in one database transaction.
     *
     * @param callable(UserRecord): void $mutation
     */
    public function consume(UserSecurityTokenType $type, string $rawToken, callable $mutation): ?UserRecord
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken)) {
            return null;
        }

        $now = new DateTimeImmutable();

        return $this->entityManager->getConnection()->transactional(function () use ($type, $rawToken, $mutation, $now): ?UserRecord {
            $token = $this->tokens->findUsableForUpdate($type, hash('sha256', $rawToken), $now);
            if (null === $token || !$token->isUsableAt($now)) {
                return null;
            }

            $user = $token->user();
            $mutation($user);
            $token->markUsed($now);
            $this->entityManager->flush();

            return $user;
        });
    }
}
