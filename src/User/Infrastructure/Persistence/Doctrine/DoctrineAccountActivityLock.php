<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine;

use App\Shared\Security\AccountActivityLock;
use Doctrine\DBAL\Connection;

final readonly class DoctrineAccountActivityLock implements AccountActivityLock
{
    public function __construct(private Connection $connection) {}

    public function whileActive(string $userId, callable $work): mixed
    {
        return $this->connection->transactional(function () use ($userId, $work): mixed {
            if (false === $this->connection->fetchOne(
                'SELECT 1 FROM app_user WHERE id = :id AND is_active = TRUE FOR UPDATE',
                ['id' => $userId],
            )) {
                return null;
            }

            return $work();
        });
    }
}
