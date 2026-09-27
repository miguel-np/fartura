<?php

declare(strict_types=1);

namespace App\Recipe\UI\Security;

use App\Recipe\Domain\Model\Recipe;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<string, Recipe>
 */
final class RecipeVoter extends Voter
{
    private const EDIT = 'RECIPE_EDIT';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::EDIT === $attribute && $subject instanceof Recipe;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!$user instanceof UserInterface) {
            return false;
        }

        if (in_array('ROLE_ADMIN', $user->getRoles(), true) || in_array('ROLE_EDITOR', $user->getRoles(), true)) {
            return true;
        }

        return self::EDIT === $attribute
            && $user instanceof UserRecord
            && $subject->authorId() === $user->id();
    }
}
