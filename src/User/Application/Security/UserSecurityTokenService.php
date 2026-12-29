<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\Shared\Security\AccountActivityLock;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserSecurityTokenRecord;
use App\User\Infrastructure\Persistence\Doctrine\UserSecurityTokenRepository;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Component\Uid\Uuid;

final class UserSecurityTokenService
{
    public function __construct(
        private readonly UserSecurityTokenRepository $tokens,
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountActivityLock $accounts,
    ) {}

    public function issue(UserRecord $user, UserSecurityTokenType $type, DateInterval $ttl): string
    {
        return $this->tryIssue($user, $type, $ttl)
            ?? throw new DomainException('Cannot issue a token for an unavailable account.');
    }

    public function tryIssue(UserRecord $user, UserSecurityTokenType $type, DateInterval $ttl): ?string
    {
        return $this->accounts->whileActive($user->id(), function () use ($user, $type, $ttl): ?string {
            $email = $user->email();
            $sessionVersion = $user->getSessionVersion();
            $verified = $user->isEmailVerified();
            $this->entityManager->refresh($user);
            if ($email !== $user->email() || $sessionVersion !== $user->getSessionVersion() || $verified !== $user->isEmailVerified()) {
                return null;
            }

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
        });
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

        $hash = hash('sha256', $rawToken);
        $candidate = $this->tokens->findUsable($type, $hash, new DateTimeImmutable());
        if (null === $candidate) {
            return null;
        }

        // Lock the owner before the token, in the same order as account closure.
        return $this->accounts->whileActive($candidate->user()->id(), function () use ($type, $hash, $mutation): ?UserRecord {
            $now = new DateTimeImmutable();
            $token = $this->tokens->findUsableForUpdate($type, $hash, $now);
            if (null === $token || !$token->isUsableAt($now)) {
                return null;
            }

            $user = $token->user();
            $this->entityManager->refresh($user);
            $mutation($user);
            $token->markUsed($now);
            $this->entityManager->flush();

            return $user;
        });
    }
}
