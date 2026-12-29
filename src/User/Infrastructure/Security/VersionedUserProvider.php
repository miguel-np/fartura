<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\EntityUserProvider;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;

/** @extends EntityUserProvider<UserRecord> */
final class VersionedUserProvider extends EntityUserProvider
{
    public function __construct(ManagerRegistry $registry, private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct($registry, UserRecord::class, 'email');
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof UserRecord) {
            throw new UnsupportedUserException('Unsupported authenticated account.');
        }

        $expectedVersion = $user->getSessionVersion();
        // Refresh from PostgreSQL even if the entity is already in Doctrine's identity map.
        $refreshed = $this->entityManager->createQuery('SELECT account FROM ' . UserRecord::class . ' account WHERE account.id = :id')
            ->setParameter('id', $user->id())
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if (!$refreshed instanceof UserRecord
            || !$refreshed->isActive() || !$refreshed->isEmailVerified()
            || $expectedVersion !== $refreshed->getSessionVersion()) {
            throw new UserNotFoundException('Authenticated account is no longer available.');
        }

        return $refreshed;
    }
}
