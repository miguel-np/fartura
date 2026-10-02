<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Infrastructure\Persistence\Doctrine\Entity;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UserRecordTest extends TestCase
{
    public function testNormalizesEmailAndAlwaysIncludesUserRole(): void
    {
        $user = new UserRecord(
            '00000000-0000-4000-8000-000000000001',
            '  ADMIN@EXAMPLE.COM ',
            'hash',
            ['ROLE_ADMIN'],
        );

        self::assertSame('admin@example.com', $user->getUserIdentifier());
        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertTrue($user->isEmailVerified());
    }

    public function testNewUserCanBeMarkedUnverifiedAndVerified(): void
    {
        $user = new UserRecord(
            '00000000-0000-4000-8000-000000000003',
            'verify@example.com',
            'hash',
        );

        $user->markEmailUnverified();
        self::assertFalse($user->isEmailVerified());

        $user->verifyEmail();
        self::assertTrue($user->isEmailVerified());
    }

    public function testRejectsInvalidEmail(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new UserRecord(
            '00000000-0000-4000-8000-000000000002',
            'not-an-email',
            'hash',
        );
    }
}
