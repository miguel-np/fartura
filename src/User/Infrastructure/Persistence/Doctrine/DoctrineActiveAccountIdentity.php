<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine;

use App\Shared\Security\ActiveAccountIdentity;
use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineActiveAccountIdentity implements ActiveAccountIdentity
{
    public function __construct(private Connection $connection) {}

    public function requireActive(string $userId): string
    {
        if (!Uuid::isValid($userId)) {
            throw new RuntimeException('Authenticated account identifier is invalid.');
        }
        $id = $this->connection->fetchOne(
            'SELECT id FROM app_user WHERE id = :id AND is_active = TRUE',
            ['id' => $userId],
        );
        if (!is_string($id) || '' === $id) {
            throw new RuntimeException('Authenticated active account was not found.');
        }

        return $id;
    }
}
