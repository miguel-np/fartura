<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\Shared\Security\AccountActivityLock;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Persistence\Doctrine\UserSecurityTokenRepository;
use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class AccountCredentialService
{
    public function __construct(
        private AccountActivityLock $accounts,
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private AccountSecondFactorVerifier $secondFactor,
        private UserSecurityTokenRepository $tokens,
        private UserSecurityTokenService $tokenService,
    ) {}

    public function changePassword(UserRecord $actor, string $currentPassword, string $newPassword, string $confirmation, string $secondFactor): void
    {
        $this->withCurrentAccount($actor, function (UserRecord $account) use ($currentPassword, $newPassword, $confirmation, $secondFactor): true {
            $this->requireCurrentPassword($account, $currentPassword);
            if (mb_strlen($newPassword) < 12 || $newPassword !== $confirmation) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::PasswordPolicyInvalid);
            }

            $this->requireSecondFactor($account, $secondFactor);
            $account->changePasswordHash($this->passwordHasher->hashPassword($account, $newPassword));
            $this->tokens->revokeAllActive($account, new DateTimeImmutable());
            $this->entityManager->flush();

            return true;
        });
    }

    /** Return the verification token only once the credential transaction has committed. */
    public function changeEmail(UserRecord $actor, string $currentPassword, string $newEmail, string $secondFactor): string
    {
        $newEmail = mb_strtolower(trim($newEmail));

        return $this->withCurrentAccount($actor, function (UserRecord $account) use ($currentPassword, $newEmail, $secondFactor): string {
            $this->requireCurrentPassword($account, $currentPassword);
            if (false === filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::EmailInvalid);
            }
            if ($newEmail === $account->email()) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::EmailUnchanged);
            }
            if (null !== $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $newEmail])) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::EmailInUse);
            }

            $this->requireSecondFactor($account, $secondFactor);
            $account->changeEmail($newEmail);
            $this->tokens->revokeAllActive($account, new DateTimeImmutable());
            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                // A concurrent account can claim the new email after the initial lookup.
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::EmailInUse);
            }

            return $this->tokenService->issue($account, UserSecurityTokenType::EmailVerification, new DateInterval('P1D'));
        });
    }

    public function revokeAllSessions(UserRecord $actor): void
    {
        $this->withCurrentAccount($actor, function (UserRecord $account): true {
            $account->revokeSessions();
            $this->entityManager->flush();

            return true;
        });
    }

    /**
     * @template T of string|true
     * @param callable(UserRecord): T $mutation
     * @return T
     */
    private function withCurrentAccount(UserRecord $actor, callable $mutation): string|true
    {
        $expectedVersion = $actor->getSessionVersion();
        $expectedEmail = $actor->email();

        return $this->accounts->whileActive($actor->id(), function () use ($actor, $expectedVersion, $expectedEmail, $mutation) {
            $this->entityManager->refresh($actor);
            if (!$actor->isEmailVerified() || $expectedVersion !== $actor->getSessionVersion() || $expectedEmail !== $actor->email()) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::StaleSession);
            }

            return $mutation($actor);
        }) ?? throw new AccountSecurityChangeRejected(AccountSecurityRejection::StaleSession);
    }

    private function requireCurrentPassword(UserRecord $account, string $password): void
    {
        if (!$this->passwordHasher->isPasswordValid($account, $password)) {
            throw new AccountSecurityChangeRejected(AccountSecurityRejection::CurrentPasswordInvalid);
        }
    }

    private function requireSecondFactor(UserRecord $account, string $code): void
    {
        if (!$this->secondFactor->verify($account, $code)) {
            throw new AccountSecurityChangeRejected(AccountSecurityRejection::SecondFactorInvalid);
        }
    }
}
