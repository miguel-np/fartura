<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateInterval;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;

final class TwoFactorTransactionTest extends FunctionalWebTestCase
{
    public function testVerificationRejectsRecoveryCodeConsumedByAnotherRequest(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser(true);
        $this->login($client, $user);
        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/verificar');
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $other = DriverManager::getConnection($connection->getParams());
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $ran = false;
        $listener = static function (ControllerEvent $event) use ($other, $user, &$ran): void {
            if ('account_2fa_verify' === $event->getRequest()->attributes->get('_route') && $event->getRequest()->isMethod('POST')) {
                // A competing authenticated request has consumed the only valid recovery code.
                $other->executeStatement('UPDATE app_user SET two_factor_recovery_codes = CAST(:codes AS JSON) WHERE id = :id', ['codes' => '[]', 'id' => $user->id()]);
                $ran = true;
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener, 100);
        try {
            $client->submit($crawler->filter('form.auth-form')->form(['code' => 'AAAAA-BBBBB']));
            self::assertTrue($ran);
            self::assertResponseStatusCodeSame(422);
            self::assertNotTrue($client->getRequest()->getSession()->get('_fartura_2fa_verified', false));
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
            $other->close();
        }
        $client->request('GET', '/es/perfil');
        self::assertResponseRedirects('/es/cuenta/seguridad/2fa/verificar');
    }

    public function testChangingSecondFactorRevokesOutstandingRecoveryTokens(): void
    {
        $client = static::createClient();
        $user = $this->createUser(false);
        $token = static::getContainer()->get(UserSecurityTokenService::class)->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $this->login($client, $user);
        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/configurar');
        $totp = static::getContainer()->get(TotpService::class);
        $secret = $crawler->filter('#two-factor-secret')->text();
        $client->submit($crawler->filter('form.auth-form')->form([
            'current_password' => 'correct-password', 'code' => $totp->code($secret, intdiv(time(), 30)),
        ]));
        self::assertResponseIsSuccessful();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM user_security_token WHERE token_hash = :hash AND revoked_at IS NULL AND used_at IS NULL', ['hash' => hash('sha256', $token)]));
        $account = $manager->find(UserRecord::class, $user->id());
        self::assertInstanceOf(UserRecord::class, $account);
        $newToken = static::getContainer()->get(UserSecurityTokenService::class)->issue($account, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $crawler = $client->request('GET', '/es/cuenta/seguridad');
        $client->submit($crawler->filter('form[action$="/desactivar"]')->form([
            'current_password' => 'correct-password', 'code' => $totp->code($secret, intdiv(time(), 30)),
        ]));
        self::assertResponseRedirects('/es/cuenta/seguridad', 303);
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM user_security_token WHERE token_hash = :hash AND revoked_at IS NULL AND used_at IS NULL', ['hash' => hash('sha256', $newToken)]));
    }

    public function testSecondFactorEnrollmentRejectsAConcurrentCredentialChange(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser(false);
        $version = $user->getSessionVersion();
        $this->login($client, $user);
        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/configurar');
        $secret = $crawler->filter('#two-factor-secret')->text();
        $totp = static::getContainer()->get(TotpService::class);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $other = DriverManager::getConnection($connection->getParams());
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $listener = static function (ControllerEvent $event) use ($other, $user): void {
            if ('account_2fa_setup' === $event->getRequest()->attributes->get('_route') && $event->getRequest()->isMethod('POST')) {
                $other->executeStatement('UPDATE app_user SET password_hash = :hash, session_version = session_version + 1 WHERE id = :id', ['hash' => password_hash('changed-password', PASSWORD_BCRYPT), 'id' => $user->id()]);
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener, 100);
        try {
            $client->submit($crawler->filter('form.auth-form')->form(['current_password' => 'correct-password', 'code' => $totp->code($secret, intdiv(time(), 30))]));
            self::assertResponseRedirects('/es/acceder', 303);
            self::assertFalse((bool) $connection->fetchOne('SELECT two_factor_enabled FROM app_user WHERE id = :id', ['id' => $user->id()]));
            self::assertSame($version + 1, (int) $connection->fetchOne('SELECT session_version FROM app_user WHERE id = :id', ['id' => $user->id()]));
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
            $other->close();
        }
    }

    public function testEnrollmentRollsBackWhenTokenRevocationFails(): void
    {
        $client = static::createClient();
        $user = $this->createUser(false);
        $version = $user->getSessionVersion();
        $token = static::getContainer()->get(UserSecurityTokenService::class)->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $this->login($client, $user);
        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/configurar');
        $secret = $crawler->filter('#two-factor-secret')->text();
        $totp = static::getContainer()->get(TotpService::class);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_conflict_factor_token_revocation() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic factor token revocation failure'; END; $$
            SQL);
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER test_conflict_factor_token_revocation BEFORE UPDATE OF revoked_at ON user_security_token FOR EACH ROW WHEN (NEW.user_id = '%s'::uuid) EXECUTE FUNCTION test_conflict_factor_token_revocation()",
            $user->id(),
        ));
        try {
            $client->catchExceptions(false);
            try {
                $client->submit($crawler->filter('form.auth-form')->form(['current_password' => 'correct-password', 'code' => $totp->code($secret, intdiv(time(), 30))]));
                self::fail('The synthetic revocation failure must abort enrollment.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('synthetic factor token revocation failure', $exception->getMessage());
            }
            self::assertFalse((bool) $connection->fetchOne('SELECT two_factor_enabled FROM app_user WHERE id = :id', ['id' => $user->id()]));
            self::assertSame($version, (int) $connection->fetchOne('SELECT session_version FROM app_user WHERE id = :id', ['id' => $user->id()]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_security_token WHERE token_hash = :hash AND revoked_at IS NULL AND used_at IS NULL', ['hash' => hash('sha256', $token)]));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_conflict_factor_token_revocation ON user_security_token');
            $connection->executeStatement('DROP FUNCTION test_conflict_factor_token_revocation()');
        }
    }

    private function createUser(bool $configured): UserRecord
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'factor-transaction-' . bin2hex(random_bytes(6)) . '@example.test', password_hash('correct-password', PASSWORD_BCRYPT));
        if ($configured) {
            $totp = static::getContainer()->get(TotpService::class);
            $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
            $user->enableTwoFactor($cipher->encrypt($totp->generateSecret()), [password_hash('AAAAA-BBBBB', PASSWORD_DEFAULT)]);
        }
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function login(KernelBrowser $client, UserRecord $user): void
    {
        $crawler = $client->request('GET', '/es/acceder');
        $client->submit($crawler->selectButton('Acceder')->form(['_username' => $user->email(), '_password' => 'correct-password']));
        self::assertResponseRedirects();
    }
}
