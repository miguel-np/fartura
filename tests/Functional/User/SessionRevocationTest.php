<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Security\VersionedUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Uid\Uuid;

final class SessionRevocationTest extends FunctionalWebTestCase
{
    public function testPasswordChangeRevokesAuthenticatedSessionVersion(): void
    {
        $client = static::createClient();
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'session-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            ['ROLE_ADMIN'],
        );
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));

        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $secret = $totp->generateSecret();
        $user->enableTwoFactor($cipher->encrypt($secret), []);

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->refresh($user);

        $this->authenticateAdmin($client, $user, $secret, $totp);

        self::assertSame($user->getSessionVersion(), $client->getRequest()->getSession()->get('_fartura_session_version'));

        $client->request('GET', '/es/admin');
        self::assertResponseIsSuccessful();

        $previousVersion = $user->getSessionVersion();
        $user->changePasswordHash(password_hash('new-password', PASSWORD_BCRYPT));
        $entityManager->flush();

        self::assertSame($previousVersion + 1, $user->getSessionVersion());
    }

    #[DataProvider('invalidatedAccountStates')]
    public function testInvalidatedSessionCannotModifyProfile(string $change): void
    {
        $client = static::createClient();
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'session-write-' . bin2hex(random_bytes(5)) . '@example.test',
            password_hash('correct-password', PASSWORD_BCRYPT),
        );
        $user->changePublicDisplayName('Original');
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($user);
        $manager->flush();
        $id = $user->id();

        $crawler = $client->request('GET', '/es/acceder');
        $client->submit($crawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'correct-password',
        ]));
        self::assertResponseRedirects('/es');
        $crawler = $client->request('GET', '/es/perfil');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/es/perfil"]')->form(['public_name' => 'Changed after revocation']);

        // Model the durable database invalidation without deleting the Redis session.
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE app_user SET ' . $change . ' WHERE id = :id',
            ['id' => $id],
        );

        $client->submit($form);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('Original', $connection->fetchOne(
            'SELECT public_display_name FROM app_user WHERE id = :id',
            ['id' => $id],
        ));
        self::assertResponseRedirects('/es/acceder');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidatedAccountStates(): iterable
    {
        yield 'version revoked' => ['session_version = session_version + 1'];
        yield 'account disabled' => ['is_active = FALSE'];
        yield 'email no longer verified' => ['email_verified_at = NULL'];
        yield 'password changed' => ["password_hash = 'synthetic-replaced-password-hash'"];
        yield 'roles changed' => [<<<'SQL'
            roles = '["ROLE_USER","ROLE_EDITOR"]'
            SQL];
    }

    public function testSessionRefreshDoesNotTrustAnAlreadyManagedAccountSnapshot(): void
    {
        static::createClient();
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'session-stale-' . bin2hex(random_bytes(5)) . '@example.test',
            'placeholder',
        );
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($user);
        $manager->flush();
        $manager->getConnection()->executeStatement(
            'UPDATE app_user SET session_version = session_version + 1 WHERE id = :id',
            ['id' => $user->id()],
        );

        $this->expectException(UserNotFoundException::class);
        static::getContainer()->get(VersionedUserProvider::class)->refreshUser($user);
    }

    private function authenticateAdmin(KernelBrowser $client, UserRecord $user, string $secret, TotpService $totp): void
    {
        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/admin/2fa/verify');

        $crawler = $client->request('GET', '/admin/2fa/verify');
        $form = $crawler->selectButton('Verificar')->form([
            '_token' => $crawler->filterXPath('//input[@name="_token"]')->attr('value'),
            'code' => $totp->code($secret, intdiv(time(), 30)),
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/admin');
    }
}
