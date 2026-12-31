<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Persistence\Doctrine\Entity;

use App\Shared\Security\PublicProfileUserInterface;
use App\User\Domain\Model\UserRole;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class UserRecord implements PublicProfileUserInterface, PasswordAuthenticatedUserInterface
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
        #[ORM\Column(name: 'public_display_name', type: 'string', length: 80, nullable: true)]
        private ?string $publicDisplayName = null,
        /** @var array{nonce:string,ciphertext:string}|null */
        #[ORM\Column(name: 'two_factor_secret', type: 'json', nullable: true)]
        private ?array $twoFactorSecret = null,
        /** @var array<int,string> */
        #[ORM\Column(name: 'two_factor_recovery_codes', type: 'json')]
        private array $twoFactorRecoveryCodes = [],
        #[ORM\Column(name: 'two_factor_enabled', type: 'boolean')]
        private bool $twoFactorEnabled = false,
        #[ORM\Column(name: 'email_verified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?DateTimeImmutable $emailVerifiedAt = null,
        bool $emailVerified = true,
        #[ORM\Column(name: 'session_version', type: 'integer')]
        private int $sessionVersion = 1,
    ) {
        $this->email = self::normalizeEmail($email);
        $this->roles = array_values(array_unique(array_merge(['ROLE_USER'], $roles)));
        $this->emailVerifiedAt = $emailVerified ? new DateTimeImmutable() : null;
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

    public function isEmailVerified(): bool
    {
        return null !== $this->emailVerifiedAt;
    }

    public function markEmailUnverified(): void
    {
        $this->emailVerifiedAt = null;
    }

    public function verifyEmail(): void
    {
        $this->emailVerifiedAt ??= new DateTimeImmutable();
    }

    public function hasEditorialRole(): bool
    {
        return in_array(UserRole::Editor->value, $this->roles, true);
    }

    public function setEditorialRole(bool $grant): void
    {
        if ($grant === $this->hasEditorialRole()) {
            return;
        }

        if ($grant) {
            $this->roles[] = UserRole::Editor->value;
        } else {
            $this->roles = array_values(array_diff($this->roles, [UserRole::Editor->value]));
        }
        $this->revokeSessions();
    }

    public function isAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function isTwoFactorEnabled(): bool
    {
        return $this->twoFactorEnabled;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    /**
     * @param array{nonce:string,ciphertext:string} $encryptedSecret
     * @param list<string> $recoveryCodes
     */
    public function enableTwoFactor(array $encryptedSecret, array $recoveryCodes): void
    {
        $this->twoFactorSecret = $encryptedSecret;
        $this->twoFactorRecoveryCodes = $recoveryCodes;
        $this->twoFactorEnabled = true;
        $this->revokeSessions();
    }

    /** @return array{nonce:string,ciphertext:string} */
    public function getTwoFactorSecret(): array
    {
        if (null === $this->twoFactorSecret) {
            throw new \LogicException('2FA is not configured.');
        }

        return $this->twoFactorSecret;
    }

    public function consumeRecoveryCode(string $code): bool
    {
        foreach ($this->twoFactorRecoveryCodes as $index => $hash) {
            if (password_verify(strtoupper($code), $hash)) {
                unset($this->twoFactorRecoveryCodes[$index]);
                $this->twoFactorRecoveryCodes = array_values($this->twoFactorRecoveryCodes);

                return true;
            }
        }

        return false;
    }

    public function disableTwoFactor(): void
    {
        $this->twoFactorSecret = null;
        $this->twoFactorRecoveryCodes = [];
        $this->twoFactorEnabled = false;
        $this->revokeSessions();
    }

    public function deactivate(): void
    {
        $this->active = false;
        $this->revokeSessions();
    }

    public function anonymizeForDeletion(): void
    {
        $this->email = 'deleted+' . $this->id . '@privacy.invalid';
        $this->passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $this->roles = ['ROLE_USER'];
        $this->active = false;
        $this->publicDisplayName = 'Usuario eliminado';
        $this->twoFactorSecret = null;
        $this->twoFactorRecoveryCodes = [];
        $this->twoFactorEnabled = false;
        $this->emailVerifiedAt = null;
        $this->revokeSessions();
    }

    public function email(): string
    {
        return $this->email;
    }

    public function changeEmail(string $email): void
    {
        $email = self::normalizeEmail($email);
        if ($email === $this->email) {
            return;
        }

        $this->email = $email;
        $this->markEmailUnverified();
        $this->revokeSessions();
    }

    public function changePasswordHash(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
        $this->revokeSessions();
    }

    public function revokeSessions(): void
    {
        ++$this->sessionVersion;
    }

    public function publicDisplayName(): ?string
    {
        return $this->publicDisplayName;
    }

    public function changePublicDisplayName(string $displayName): void
    {
        $displayName = trim($displayName);
        if ('' === $displayName || mb_strlen($displayName) > 80) {
            throw new InvalidArgumentException('Public display name must contain between 1 and 80 characters.');
        }

        $this->publicDisplayName = $displayName;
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
