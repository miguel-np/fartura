<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Security;

use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class RecipePublisherPolicyTest extends TestCase
{
    public function testOnlyConfiguredImmutableIdentityWithExplicitEditorialRoleIsAuthorized(): void
    {
        $id = Uuid::v7()->toRfc4122();
        $policy = new RecipePublisherPolicy($id);
        self::assertTrue($policy->allows($this->user($id, ['ROLE_EDITOR'], 'old@example.test')));
        self::assertTrue($policy->allows($this->user($id, ['ROLE_EDITOR'], 'changed@example.test')));
        self::assertTrue($policy->allows($this->user($id, ['ROLE_ADMIN', 'ROLE_EDITOR'])));
        self::assertFalse($policy->allows($this->user($id, ['ROLE_ADMIN'])));
        self::assertFalse($policy->allows($this->user($id, ['ROLE_USER'])));
        self::assertFalse($policy->allows($this->user(Uuid::v7()->toRfc4122(), ['ROLE_EDITOR'])));
        self::assertFalse($policy->allows(null));
        foreach (['', 'not-an-uuid', 'old@example.test'] as $invalid) {
            self::assertFalse((new RecipePublisherPolicy($invalid))->allows($this->user($id, ['ROLE_EDITOR'])));
        }
    }

    /** @param list<string> $roles */
    private function user(string $id, array $roles, string $email = 'fixture@example.test'): IdentifiableUserInterface
    {
        $user = $this->createStub(IdentifiableUserInterface::class);
        $user->method('getUserId')->willReturn($id);
        $user->method('getRoles')->willReturn($roles);
        $user->method('getUserIdentifier')->willReturn($email);

        return $user;
    }
}
