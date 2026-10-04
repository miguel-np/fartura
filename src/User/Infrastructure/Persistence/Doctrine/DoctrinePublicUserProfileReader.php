<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine;

use App\Shared\Security\PublicUserProfileReader;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrinePublicUserProfileReader implements PublicUserProfileReader
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function publicDisplayNameFor(string $userId): ?string
    {
        $user = $this->entityManager->find(UserRecord::class, $userId);

        return $user instanceof UserRecord ? $user->publicDisplayName() : null;
    }
}
