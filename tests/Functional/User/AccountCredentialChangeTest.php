<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Shared\Infrastructure\Session\RedisSessionHandler;
use App\Shared\Infrastructure\Session\SessionRegistry;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\AccountCredentialService;
use App\User\Application\Security\AccountSecurityChangeRejected;
use App\User\Application\Security\AccountSecurityRejection;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateInterval;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

final class AccountCredentialChangeTest extends FunctionalWebTestCase
{
    public function testEmailChangeRollsBackWhenVerificationTokenCannotBeIssued(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $id = $user->id();
        $oldEmail = $user->email();
        $version = $user->getSessionVersion();
        $token = static::getContainer()->get(UserSecurityTokenService::class)->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $crawler = $this->loginAndOpenSecurity($client, $user);
        $registry = static::getContainer()->get(SessionRegistry::class);
        $sessionHandler = static::getContainer()->get(RedisSessionHandler::class);
        $otherSession = 'synthetic-' . bin2hex(random_bytes(16));
        self::assertTrue($sessionHandler->write($otherSession, 'synthetic-session'));
        $handle = $registry->register($otherSession, $id, 'synthetic-browser');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_reject_credential_verification() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic verification insert rollback'; END; $$
            SQL);
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER test_credential_verification_failure BEFORE INSERT ON user_security_token FOR EACH ROW WHEN (NEW.user_id = '%s'::uuid) EXECUTE FUNCTION test_reject_credential_verification()",
            $id,
        ));

        try {
            $client->catchExceptions(false);
            try {
                $client->submit($crawler->filter('form[action$="/correo"]')->form([
                    'new_email' => 'changed-' . bin2hex(random_bytes(5)) . '@example.test',
                    'current_password' => 'correct-password',
                ]));
                self::fail('Expected the synthetic verification insert failure.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('synthetic verification insert rollback', $exception->getMessage());
            }

            self::assertSame($oldEmail, $connection->fetchOne('SELECT email FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertSame($version, (int) $connection->fetchOne('SELECT session_version FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertNotFalse($connection->fetchOne('SELECT email_verified_at FROM app_user WHERE id = :id AND email_verified_at IS NOT NULL', ['id' => $id]));
            self::assertSame(1, (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM user_security_token WHERE token_hash = :hash AND revoked_at IS NULL AND used_at IS NULL',
                ['hash' => hash('sha256', $token)],
            ));
            self::assertSame('synthetic-session', $sessionHandler->read($otherSession));
            self::assertContains($handle, array_column($registry->list($id), 'handle'));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_credential_verification_failure ON user_security_token');
            $connection->executeStatement('DROP FUNCTION test_reject_credential_verification()');
            $registry->revoke($id, $handle);
        }
    }

    public function testPasswordChangeRollsBackWithoutRevokingSessionsOnDatabaseFailure(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $id = $user->id();
        $version = $user->getSessionVersion();
        $oldHash = $user->getPassword();
        $crawler = $this->loginAndOpenSecurity($client, $user);
        $registry = static::getContainer()->get(SessionRegistry::class);
        $sessionHandler = static::getContainer()->get(RedisSessionHandler::class);
        $otherSession = 'synthetic-' . bin2hex(random_bytes(16));
        self::assertTrue($sessionHandler->write($otherSession, 'synthetic-session'));
        $handle = $registry->register($otherSession, $id, 'synthetic-browser');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_reject_credential_password() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic password update rollback'; END; $$
            SQL);
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER test_credential_password_failure BEFORE UPDATE OF password_hash ON app_user FOR EACH ROW WHEN (OLD.id = '%s'::uuid) EXECUTE FUNCTION test_reject_credential_password()",
            $id,
        ));

        try {
            $client->catchExceptions(false);
            try {
                $client->submit($crawler->filter('form[action$="/contrasena"]')->form([
                    'new_password' => 'new-secure-password',
                    'new_password_confirmation' => 'new-secure-password',
                    'current_password' => 'correct-password',
                ]));
                self::fail('Expected the synthetic password update failure.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('synthetic password update rollback', $exception->getMessage());
            }

            self::assertSame($oldHash, $connection->fetchOne('SELECT password_hash FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertSame($version, (int) $connection->fetchOne('SELECT session_version FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertSame('synthetic-session', $sessionHandler->read($otherSession));
            self::assertContains($handle, array_column($registry->list($id), 'handle'));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_credential_password_failure ON app_user');
            $connection->executeStatement('DROP FUNCTION test_reject_credential_password()');
            $registry->revoke($id, $handle);
        }
    }

    public function testPasswordChangeInvalidatesPreviousRecoveryToken(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $token = static::getContainer()->get(UserSecurityTokenService::class)->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $crawler = $this->loginAndOpenSecurity($client, $user);
        $client->submit($crawler->filter('form[action$="/contrasena"]')->form([
            'new_password' => 'new-secure-password',
            'new_password_confirmation' => 'new-secure-password',
            'current_password' => 'correct-password',
        ]));
        self::assertResponseRedirects('/es/acceder', 303);
        $client->request('GET', '/recuperar-contrasena/' . $token);
        self::assertResponseStatusCodeSame(410);
    }

    public function testEmailChangeInvalidatesPreviousRecoveryToken(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $token = static::getContainer()->get(UserSecurityTokenService::class)->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $crawler = $this->loginAndOpenSecurity($client, $user);
        $client->submit($crawler->filter('form[action$="/correo"]')->form([
            'new_email' => 'changed-' . bin2hex(random_bytes(5)) . '@example.test',
            'current_password' => 'correct-password',
        ]));
        self::assertResponseRedirects('/es/acceder', 303);
        $client->request('GET', '/recuperar-contrasena/' . $token);
        self::assertResponseStatusCodeSame(410);
    }

    public function testStaleAuthenticatedAccountCannotChangeCredentials(): void
    {
        static::createClient();
        $user = $this->createUser();
        $id = $user->id();
        $oldHash = $user->getPassword();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'UPDATE app_user SET session_version = session_version + 1 WHERE id = :id',
            ['id' => $id],
        );

        try {
            static::getContainer()->get(AccountCredentialService::class)->changePassword($user, 'correct-password', 'new-secure-password', 'new-secure-password', '');
            self::fail('Expected stale authorization to be rejected.');
        } catch (AccountSecurityChangeRejected $exception) {
            self::assertSame(AccountSecurityRejection::StaleSession, $exception->reason);
        }

        self::assertSame($oldHash, $connection->fetchOne('SELECT password_hash FROM app_user WHERE id = :id', ['id' => $id]));
    }

    public function testCredentialChangeConsumesRecoveryCodeOnlyOnSuccess(): void
    {
        static::createClient();
        $user = $this->createUser();
        $code = 'ABCDE-12345';
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $user->enableTwoFactor($cipher->encrypt($totp->generateSecret()), [password_hash($code, PASSWORD_DEFAULT)]);
        $manager->flush();
        $service = static::getContainer()->get(AccountCredentialService::class);

        try {
            $service->changePassword($user, 'correct-password', 'short', 'short', $code);
            self::fail('Expected password policy to reject the change.');
        } catch (AccountSecurityChangeRejected $exception) {
            self::assertSame(AccountSecurityRejection::PasswordPolicyInvalid, $exception->reason);
        }
        try {
            $service->changePassword($user, 'correct-password', 'new-secure-password', 'new-secure-password', 'WRONG');
            self::fail('Expected invalid second factor to be rejected.');
        } catch (AccountSecurityChangeRejected $exception) {
            self::assertSame(AccountSecurityRejection::SecondFactorInvalid, $exception->reason);
        }

        $service->changePassword($user, 'correct-password', 'new-secure-password', 'new-secure-password', $code);
        self::assertTrue(password_verify('new-secure-password', $user->getPassword()));
        try {
            $service->changePassword($user, 'new-secure-password', 'another-secure-password', 'another-secure-password', $code);
            self::fail('Expected recovery code to be single-use.');
        } catch (AccountSecurityChangeRejected $exception) {
            self::assertSame(AccountSecurityRejection::SecondFactorInvalid, $exception->reason);
        }
    }

    public function testClosingAllSessionsCommitsVersionBeforeRemovingSessionData(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $id = $user->id();
        $version = $user->getSessionVersion();
        $crawler = $this->loginAndOpenSecurity($client, $user);
        $registry = static::getContainer()->get(SessionRegistry::class);
        $handler = static::getContainer()->get(RedisSessionHandler::class);
        $otherSession = 'synthetic-' . bin2hex(random_bytes(16));
        self::assertTrue($handler->write($otherSession, 'synthetic-session'));
        $handle = $registry->register($otherSession, $id, 'synthetic-browser');
        try {
            $client->submit($crawler->filter('form[action$="/cerrar-todas"]')->form());
            self::assertResponseRedirects('/es/acceder', 303);
            self::assertSame($version + 1, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
                'SELECT session_version FROM app_user WHERE id = :id',
                ['id' => $id],
            ));
            self::assertSame('', $handler->read($otherSession));
        } finally {
            $registry->revoke($id, $handle);
        }
    }

    public function testRejectedCredentialChangesLeaveAccountAndTokensIntactAndConsumeRateLimit(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $other = $this->createUser();
        $id = $user->id();
        $oldEmail = $user->email();
        $oldHash = $user->getPassword();
        $version = $user->getSessionVersion();
        $token = static::getContainer()->get(UserSecurityTokenService::class)->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $crawler = $this->loginAndOpenSecurity($client, $user);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $passwordForm = 'form[action$="/contrasena"]';
        $emailForm = 'form[action$="/correo"]';
        $validPassword = ['current_password' => 'correct-password', 'new_password' => 'new-secure-password', 'new_password_confirmation' => 'new-secure-password'];
        $cases = [
            [$passwordForm, array_replace($validPassword, ['current_password' => 'wrong-password']), 'Comprueba tu contraseña actual'],
            [$passwordForm, array_replace($validPassword, ['new_password' => 'short', 'new_password_confirmation' => 'short']), 'Usa una contraseña de al menos 12 caracteres'],
            [$emailForm, ['current_password' => 'correct-password', 'new_email' => 'not-an-email'], 'Introduce una dirección de correo válida'],
            [$emailForm, ['current_password' => 'correct-password', 'new_email' => $oldEmail], 'El nuevo correo debe ser distinto'],
            [$emailForm, ['current_password' => 'correct-password', 'new_email' => $other->email()], 'Ese correo electrónico ya está en uso'],
            [$passwordForm, $validPassword, 'Por seguridad, espera un momento'],
        ];
        foreach ($cases as [$selector, $fields, $message]) {
            $client->submit($crawler->filter($selector)->form($fields));
            self::assertResponseRedirects('/es/cuenta/seguridad', 303);
            $crawler = $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($message, (string) $client->getResponse()->getContent());
            self::assertSame($oldEmail, $connection->fetchOne('SELECT email FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertSame($oldHash, $connection->fetchOne('SELECT password_hash FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertSame($version, (int) $connection->fetchOne('SELECT session_version FROM app_user WHERE id = :id', ['id' => $id]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_security_token WHERE token_hash = :hash AND revoked_at IS NULL AND used_at IS NULL', ['hash' => hash('sha256', $token)]));
        }
        $client->request('POST', '/es/cuenta/seguridad/contrasena', $validPassword);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($oldHash, $connection->fetchOne('SELECT password_hash FROM app_user WHERE id = :id', ['id' => $id]));
    }

    private function createUser(): UserRecord
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'credential-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash('correct-password', PASSWORD_BCRYPT),
        );
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function loginAndOpenSecurity(KernelBrowser $client, UserRecord $user): Crawler
    {
        $crawler = $client->request('GET', '/es/acceder');
        $client->submit($crawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'correct-password',
        ]));
        self::assertResponseRedirects('/es');
        $crawler = $client->request('GET', '/es/cuenta/seguridad');
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
