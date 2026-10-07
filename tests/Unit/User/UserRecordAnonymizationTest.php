<?php

declare(strict_types=1);

namespace App\Tests\Unit\User;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class UserRecordAnonymizationTest extends TestCase
{
    public function testAnonymizationRemovesPersonalAndSecurityState(): void
    {
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'person@example.test',
            password_hash('old-password', PASSWORD_DEFAULT),
            ['ROLE_USER', 'ROLE_EDITOR'],
            true,
            'Persona',
        );
        $user->enableTwoFactor(
            ['nonce' => 'nonce', 'ciphertext' => 'ciphertext'],
            [password_hash('AAAAA-BBBBB', PASSWORD_DEFAULT)],
        );

        $userId = $user->getUserId();
        $originalSessionVersion = $user->getSessionVersion();
        $user->anonymizeForDeletion();

        self::assertSame($userId, $user->getUserId());
        self::assertFalse($user->isActive());
        self::assertSame('Usuario eliminado', $user->publicDisplayName());
        self::assertNotSame('person@example.test', $user->email());
        self::assertStringStartsWith('deleted+', $user->email());
        self::assertStringEndsWith('@privacy.invalid', $user->email());
        self::assertFalse($user->isEmailVerified());
        self::assertFalse($user->isTwoFactorEnabled());
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertGreaterThan($originalSessionVersion, $user->getSessionVersion());
        self::assertFalse(password_verify('old-password', $user->getPassword()));
        self::assertFalse($user->consumeRecoveryCode('AAAAA-BBBBB'));
    }
}
