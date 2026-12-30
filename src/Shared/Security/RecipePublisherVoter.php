<?php

declare(strict_types=1);

namespace App\Shared\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<string, mixed> */
final class RecipePublisherVoter extends Voter
{
    public function __construct(private readonly RecipePublisherPolicy $publisher) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return RecipePublisherPolicy::ATTRIBUTE === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        return $this->publisher->allows($token->getUser());
    }
}
