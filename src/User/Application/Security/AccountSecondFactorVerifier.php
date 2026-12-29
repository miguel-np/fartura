<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;

final readonly class AccountSecondFactorVerifier
{
    public function __construct(private TotpService $totp, private TwoFactorSecretCipher $cipher) {}

    /** Recovery codes are consumed by the caller's account transaction. */
    public function verify(UserRecord $account, string $code): bool
    {
        if (!$account->isTwoFactorEnabled()) {
            return true;
        }

        $code = trim($code);
        if (preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code)) {
            return $account->consumeRecoveryCode($code);
        }
        if (preg_match('/^\d{6}$/', $code)) {
            return $this->totp->verify($this->cipher->decrypt($account->getTwoFactorSecret()), $code);
        }

        return false;
    }
}
