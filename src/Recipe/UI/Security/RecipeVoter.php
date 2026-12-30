<?php

declare(strict_types=1);

namespace App\Recipe\UI\Security;

use App\Recipe\Domain\Model\Recipe;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, Recipe>
 */
final class RecipeVoter extends Voter
{
    private const EDIT = 'RECIPE_EDIT';

    public function __construct(private readonly RecipePublisherPolicy $publisher) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::EDIT === $attribute && $subject instanceof Recipe;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        return $user instanceof IdentifiableUserInterface
            && $this->publisher->allows($user)
            && $subject->authorId() === $user->getUserId();
    }
}
