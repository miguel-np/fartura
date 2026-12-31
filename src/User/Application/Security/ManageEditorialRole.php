<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use App\Shared\Security\RecipePublisherPolicy;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ManageEditorialRole
{
    public function __construct(
        private EntityManagerInterface $manager,
        private RecipePublisherPolicy $policy,
        #[Autowire(service: 'monolog.logger.audit')]
        private LoggerInterface $auditLogger,
    ) {}

    public function run(string $id, bool $grant, bool $confirmed): EditorialRoleChange
    {
        $result = $this->manager->wrapInTransaction(function () use ($id, $grant, $confirmed): EditorialRoleChange {
            $user = $this->manager->find(UserRecord::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (null === $user) {
                return EditorialRoleChange::UnknownAccount;
            }

            // Revocation must remain possible after rotation or account suspension.
            if ($grant) {
                if (!$this->policy->designates($id)) {
                    return EditorialRoleChange::NotDesignated;
                }
                if (!$user->isActive()) {
                    return EditorialRoleChange::Inactive;
                }
                if (!$user->isEmailVerified()) {
                    return EditorialRoleChange::Unverified;
                }
            }

            if ($grant === $user->hasEditorialRole()) {
                return EditorialRoleChange::Unchanged;
            }
            if (!$confirmed) {
                return EditorialRoleChange::Preview;
            }

            $user->setEditorialRole($grant);

            return EditorialRoleChange::Applied;
        });

        if (EditorialRoleChange::Applied === $result) {
            $this->auditLogger->notice('security.editorial_role.changed', [
                'user_id' => $id,
                'action' => $grant ? 'grant' : 'revoke',
                'source' => 'console',
            ]);
        }

        return $result;
    }
}
