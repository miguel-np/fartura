<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine\Entity;

use App\Shared\Security\IdentifiableUserInterface;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
final class UserRecord implements IdentifiableUserInterface, PasswordAuthenticatedUserInterface
{
    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $roles;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid', length: 36)]
        private readonly string $id,
        /** @var non-empty-string */
        #[ORM\Column(type: 'string', length: 320)]
        private string $email,
        #[ORM\Column(name: 'password_hash', type: 'string', length: 255)]
        private string $passwordHash,
        array $roles = [],
        #[ORM\Column(name: 'is_active', type: 'boolean')]
        private bool $active = true,
    ) {
        $this->email = self::normalizeEmail($email);
        $this->roles = array_values(array_unique(array_merge(['ROLE_USER'], $roles)));
    }

    public function getUserId(): string
    {
        return $this->id;
    }

    public function id(): string
    {
        return $this->id;
    }

    /** @return non-empty-string */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function eraseCredentials(): void {}

    public function isActive(): bool
    {
        return $this->active;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function email(): string
    {
        return $this->email;
    }

    public function changePasswordHash(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
    }

    /** @return non-empty-string */
    private static function normalizeEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));

        if ('' === $email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address.');
        }

        return $email;
    }
}
