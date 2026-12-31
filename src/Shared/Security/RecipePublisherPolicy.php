<?php

declare(strict_types=1);

namespace App\Shared\Security;

use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/** A single immutable identity may exercise the explicitly assigned editorial role. */
final readonly class RecipePublisherPolicy
{
    public const string ATTRIBUTE = 'RECIPE_PUBLISHER';

    private ?string $publisherUserId;

    public function __construct(string $configuredPublisherId)
    {
        $this->publisherUserId = Uuid::isValid($configuredPublisherId)
            ? Uuid::fromString($configuredPublisherId)->toRfc4122()
            : null;
    }

    public function designates(string $userId): bool
    {
        return $this->publisherUserId === $userId;
    }

    public function allows(?UserInterface $user): bool
    {
        return $user instanceof IdentifiableUserInterface
            && $this->designates($user->getUserId())
            && in_array('ROLE_EDITOR', $user->getRoles(), true);
    }
}
