<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\Shared\Security\AccountActivityLock;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AccountSecurityTransaction
{
    public function __construct(private AccountActivityLock $accounts, private EntityManagerInterface $entityManager) {}

    /**
     * @template T of bool|string|array
     * @param callable(UserRecord): T $work
     * @return T
     */
    public function run(UserRecord $actor, callable $work): bool|string|array
    {
        $expectedVersion = $actor->getSessionVersion();
        $expectedEmail = $actor->email();

        return $this->accounts->whileActive($actor->id(), function () use ($actor, $expectedVersion, $expectedEmail, $work) {
            $this->entityManager->refresh($actor);
            if (!$actor->isEmailVerified() || $expectedVersion !== $actor->getSessionVersion() || $expectedEmail !== $actor->email()) {
                throw new AccountSecurityChangeRejected(AccountSecurityRejection::StaleSession);
            }

            return $work($actor);
        }) ?? throw new AccountSecurityChangeRejected(AccountSecurityRejection::StaleSession);
    }
}
