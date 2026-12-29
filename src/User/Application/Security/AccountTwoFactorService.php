<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Persistence\Doctrine\UserSecurityTokenRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class AccountTwoFactorService
{
    public function __construct(
        private AccountSecurityTransaction $transaction,
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private TotpService $totp,
        private TwoFactorSecretCipher $cipher,
        private AccountSecondFactorVerifier $secondFactor,
        private UserSecurityTokenRepository $tokens,
    ) {}

    /** @return list<string> Plain recovery codes, returned only after commit. */
    public function enable(UserRecord $actor, string $password, string $secret, string $code): array
    {
        return $this->transaction->run($actor, function (UserRecord $account) use ($password, $secret, $code): array {
            if ($account->isTwoFactorEnabled()) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::StaleSession);
            }
            $this->requireCurrentPassword($account, $password);
            if (!$this->totp->verify($secret, $code)) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::SecondFactorInvalid);
            }

            $codes = [];
            for ($i = 0; $i < 10; ++$i) {
                $raw = strtoupper(bin2hex(random_bytes(5)));
                $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
            }
            $hashes = array_map(static fn(string $recovery): string => password_hash($recovery, PASSWORD_DEFAULT), $codes);
            $account->enableTwoFactor($this->cipher->encrypt($secret), $hashes);
            $this->tokens->revokeAllActive($account, new DateTimeImmutable());
            $this->entityManager->flush();

            return $codes;
        });
    }

    /** Return whether a recovery code was consumed successfully. */
    public function verify(UserRecord $actor, string $code): bool
    {
        return $this->transaction->run($actor, function (UserRecord $account) use ($code): bool {
            $this->requireEnabledFactor($account, $code);
            $recovery = 1 === preg_match('/^[A-F0-9]{5}-[A-F0-9]{5}$/i', trim($code));
            if ($recovery) {
                $this->entityManager->flush();
            }

            return $recovery;
        });
    }

    public function disable(UserRecord $actor, string $password, string $code): void
    {
        $this->transaction->run($actor, function (UserRecord $account) use ($password, $code): true {
            $this->requireCurrentPassword($account, $password);
            $this->requireEnabledFactor($account, $code);
            $account->disableTwoFactor();
            $this->tokens->revokeAllActive($account, new DateTimeImmutable());
            $this->entityManager->flush();

            return true;
        });
    }

    private function requireCurrentPassword(UserRecord $account, string $password): void
    {
        if (!$this->passwordHasher->isPasswordValid($account, $password)) {
            throw new AccountSecurityChangeRejected(AccountSecurityRejection::CurrentPasswordInvalid);
        }
    }

    private function requireEnabledFactor(UserRecord $account, string $code): void
    {
        if (!$account->isTwoFactorEnabled()) {
            throw new AccountSecurityChangeRejected(AccountSecurityRejection::StaleSession);
        }
        if (!$this->secondFactor->verify($account, $code)) {
            throw new AccountSecurityChangeRejected(AccountSecurityRejection::SecondFactorInvalid);
        }
    }
}
