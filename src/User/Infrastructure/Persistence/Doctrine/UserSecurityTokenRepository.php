<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine;

use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserSecurityTokenRecord;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserSecurityTokenRecord>
 */
final class UserSecurityTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserSecurityTokenRecord::class);
    }

    public function revokeActive(UserRecord $user, UserSecurityTokenType $type, DateTimeImmutable $now): void
    {
        $this->revoke($user, $now, $type);
    }

    public function revokeAllActive(UserRecord $user, DateTimeImmutable $now): void
    {
        $this->revoke($user, $now, null);
    }

    private function revoke(UserRecord $user, DateTimeImmutable $now, ?UserSecurityTokenType $type): void
    {
        $query = $this->createQueryBuilder('token')
            ->update()
            ->set('token.revokedAt', ':now')
            ->where('token.user = :user')
            ->andWhere('token.usedAt IS NULL')
            ->andWhere('token.revokedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('now', $now);

        if (null !== $type) {
            $query->andWhere('token.type = :type')->setParameter('type', $type->value);
        }
        $query->getQuery()->execute();
    }

    public function findUsable(UserSecurityTokenType $type, string $tokenHash, DateTimeImmutable $now): ?UserSecurityTokenRecord
    {
        $token = $this->createQueryBuilder('token')
            ->addSelect('user')
            ->innerJoin('token.user', 'user')
            ->andWhere('user.active = true')
            ->andWhere('token.type = :type')
            ->andWhere('token.tokenHash = :hash')
            ->andWhere('token.usedAt IS NULL')
            ->andWhere('token.revokedAt IS NULL')
            ->andWhere('token.expiresAt > :now')
            ->setParameter('now', $now)
            ->setParameter('type', $type->value)
            ->setParameter('hash', $tokenHash)
            ->getQuery()
            ->getOneOrNullResult();

        return $token instanceof UserSecurityTokenRecord && $token->isUsableAt($now) ? $token : null;
    }

    public function findUsableForUpdate(UserSecurityTokenType $type, string $tokenHash, DateTimeImmutable $now): ?UserSecurityTokenRecord
    {
        $query = $this->createQueryBuilder('token')
            ->addSelect('user')
            ->innerJoin('token.user', 'user')
            ->andWhere('user.active = true')
            ->andWhere('token.type = :type')
            ->andWhere('token.tokenHash = :hash')
            ->andWhere('token.usedAt IS NULL')
            ->andWhere('token.revokedAt IS NULL')
            ->andWhere('token.expiresAt > :now')
            ->setParameter('type', $type->value)
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', $now)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE);

        $result = $query->getOneOrNullResult();

        return $result instanceof UserSecurityTokenRecord ? $result : null;
    }

    public function save(UserSecurityTokenRecord $token): void
    {
        $this->getEntityManager()->persist($token);
    }
}
