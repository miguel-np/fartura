<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine;

use App\Shared\Security\AccountAnonymizer;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final readonly class DoctrineAccountAnonymizer implements AccountAnonymizer
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function anonymize(string $userId, int $expectedSessionVersion): bool
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Account anonymization requires an active transaction.');
        }
        $connection->executeStatement("SET LOCAL lock_timeout = '5s'");
        try {
            if (false === $connection->fetchOne('SELECT 1 FROM app_user WHERE id = :id FOR UPDATE', ['id' => $userId])) {
                return false;
            }
        } catch (DriverException $exception) {
            if ('55P03' !== $exception->getSQLState()) {
                throw $exception;
            }

            return false;
        }
        $account = $this->entityManager->find(UserRecord::class, $userId);
        if (!$account instanceof UserRecord) {
            return false;
        }
        $this->entityManager->refresh($account);
        if (!$account->isActive() || $account->getSessionVersion() !== $expectedSessionVersion) {
            return false;
        }

        $account->anonymizeForDeletion();
        $this->entityManager->flush();

        return true;
    }
}
