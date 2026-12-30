<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\UI\Security;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\UI\Security\RecipeVoter;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

final class RecipeVoterTest extends TestCase
{
    public function testDesignatedAuthorCanEditRecipeUsingStableUserId(): void
    {
        $userId = Uuid::v7()->toRfc4122();
        $voter = new RecipeVoter(new RecipePublisherPolicy($userId));
        $recipe = Recipe::create(
            RecipeId::fromString(Uuid::v7()->toRfc4122()),
            Slug::fromString('tortilla'),
            $userId,
            RecipeVersion::draft(1, 'Tortilla'),
        );

        $user = new StubUser($userId, ['ROLE_USER', 'ROLE_EDITOR']);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        self::assertTrue($voter->vote($token, $recipe, ['RECIPE_EDIT']) > 0);
    }

    public function testAdministratorWithoutEditorialPermissionCannotEditAnyRecipe(): void
    {
        $voter = new RecipeVoter(new RecipePublisherPolicy(Uuid::v7()->toRfc4122()));
        $recipe = Recipe::create(
            RecipeId::fromString(Uuid::v7()->toRfc4122()),
            Slug::fromString('tortilla'),
            Uuid::v7()->toRfc4122(),
            RecipeVersion::draft(1, 'Tortilla'),
        );

        $user = new StubUser(Uuid::v7()->toRfc4122(), ['ROLE_ADMIN']);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        self::assertTrue($voter->vote($token, $recipe, ['RECIPE_EDIT']) < 0);
    }
}

final class StubUser implements IdentifiableUserInterface
{
    public function __construct(
        private readonly string $userId,
        private readonly array $roles,
    ) {}

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function eraseCredentials(): void {}

    public function getUserIdentifier(): string
    {
        return $this->userId . '@example.test';
    }
}
