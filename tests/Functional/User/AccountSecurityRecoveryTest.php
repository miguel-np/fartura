<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\Tests\Support\InMemoryMailer;
use App\User\Application\Notification\Mailer;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserSecurityTokenRecord;
use DateInterval;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class AccountSecurityRecoveryTest extends FunctionalWebTestCase
{
    public function testRegistrationRequiresEmailVerificationAndTokenIsSingleUse(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();

        $email = 'verify-' . bin2hex(random_bytes(4)) . '@example.test';

        $crawler = $client->request('GET', '/es/registro');
        $form = $crawler->selectButton('Crear cuenta')->form([
            'email' => $email,
            'password' => 'a-very-long-password',
        ]);

        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Comprueba tu correo', (string) $client->getResponse()->getContent());

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = $entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $email]);

        self::assertNotNull($user);
        self::assertFalse($user->isEmailVerified());

        $message = $mailer->lastMessage();
        self::assertSame($email, $message['recipient']);
        self::assertStringContainsString('Verifica tu correo', $message['subject']);
        self::assertMatchesRegularExpression('/\/verificar-email\/([a-f0-9]{64})/', $message['body']);

        preg_match('/\/verificar-email\/([a-f0-9]{64})/', $message['body'], $matches);
        self::assertArrayHasKey(1, $matches);

        $path = '/verificar-email/' . $matches[1];
        $client->request('GET', $path);
        self::assertResponseIsSuccessful();

        $user = $entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);
        self::assertTrue($user->isEmailVerified());

        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(410);
    }

    public function testGalicianVerificationAndRecoveryLinksKeepTheirLocaleAndRemainSingleUse(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();
        $email = 'locale-gl-' . bin2hex(random_bytes(5)) . '@example.test';
        $form = $client->request('GET', '/gl/rexistro')->selectButton('Crear conta')->form(['email' => $email, 'password' => 'previous-password-123']);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        preg_match('~(/gl/verificar-correo/[a-f0-9]{64})~', $mailer->lastMessage()['body'], $verify);
        self::assertArrayHasKey(1, $verify);
        $verifyPath = $verify[1];
        $client->request('GET', $verifyPath);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="gl"]');
        self::assertSelectorTextSame('h1', 'Correo verificado');
        self::assertSelectorNotExists('.nav-language__options');
        self::assertSame('no-referrer', $client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorExists('a[href="/gl/entrar"]');
        $client->request('GET', $verifyPath);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorExists('html[lang="gl"]');
        self::assertSelectorExists('a[href="/gl/verificar-correo"]');

        $form = $client->request('GET', '/gl/recuperar-contrasinal')->selectButton('Enviar ligazón')->form(['email' => $email]);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        preg_match('~(/gl/recuperar-contrasinal/[a-f0-9]{64})~', $mailer->lastMessage()['body'], $reset);
        self::assertArrayHasKey(1, $reset);
        $resetPath = $reset[1];
        $crawler = $client->request('GET', $resetPath);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="gl"]');
        self::assertSelectorNotExists('.nav-language__options');
        self::assertSame('no-referrer', $client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $form = $crawler->selectButton('Cambiar o contrasinal')->form(['password' => 'new-password-123', 'password_confirmation' => 'new-password-123']);
        $client->submit($form);
        self::assertResponseRedirects('/gl/entrar', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'O teu contrasinal actualizouse.');
        $client->request('GET', $resetPath);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorExists('a[href="/gl/recuperar-contrasinal"]');
    }

    public function testMailDeliveryFailuresDoNotChangePublicAccountResponses(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();
        $mailer->failOnSend(true);

        $email = 'mail-failure-' . bin2hex(random_bytes(4)) . '@example.test';
        $crawler = $client->request('GET', '/es/registro');
        $form = $crawler->selectButton('Crear cuenta')->form([
            'email' => $email,
            'password' => 'a-very-long-password',
        ]);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Comprueba tu correo', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Unable to deliver the email', (string) $client->getResponse()->getContent());

        $recoveryUser = $this->createUser('mail-reset-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');
        $crawler = $client->request('GET', '/recuperar-contrasena');
        $form = $crawler->selectButton('Enviar enlace')->form(['email' => $recoveryUser->email()]);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Si existe una cuenta con ese correo', (string) $client->getResponse()->getContent());

        $verificationUser = $this->createUser('mail-verify-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');
        $verificationUser->markEmailUnverified();
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $crawler = $client->request('GET', '/verificar-email');
        $form = $crawler->selectButton('Enviar enlace')->form(['email' => $verificationUser->email()]);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Si existe una cuenta pendiente de verificación', (string) $client->getResponse()->getContent());

        $mailer->reset();
    }

    public function testPasswordResetDoesNotEnumerateAccountsAndIsSingleUse(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();

        $user = $this->createUser('reset-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');

        $unknownCrawler = $client->request('GET', '/recuperar-contrasena');
        $unknownForm = $unknownCrawler->selectButton('Enviar enlace')->form([
            'email' => 'unknown-' . bin2hex(random_bytes(4)) . '@example.test',
        ]);
        $client->submit($unknownForm);
        self::assertResponseIsSuccessful();
        $unknownContent = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Si existe una cuenta', $unknownContent);
        self::assertCount(0, $mailer->messages());

        $knownCrawler = $client->request('GET', '/recuperar-contrasena');
        $knownForm = $knownCrawler->selectButton('Enviar enlace')->form([
            'email' => $user->email(),
        ]);
        $client->submit($knownForm);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Si existe una cuenta', (string) $client->getResponse()->getContent());

        $message = $mailer->lastMessage();
        self::assertSame($user->email(), $message['recipient']);
        self::assertStringContainsString('Recupera tu contraseña', $message['subject']);
        self::assertMatchesRegularExpression('/\/recuperar-contrasena\/([a-f0-9]{64})/', $message['body']);

        preg_match('/\/recuperar-contrasena\/([a-f0-9]{64})/', $message['body'], $matches);
        self::assertArrayHasKey(1, $matches);
        $rawToken = $matches[1];

        $repository = static::getContainer()->get(EntityManagerInterface::class)->getRepository(UserSecurityTokenRecord::class);
        $tokenRecord = $repository->findOneBy([
            'user' => $user,
            'type' => UserSecurityTokenType::PasswordReset->value,
        ]);

        self::assertNotNull($tokenRecord);
        self::assertNotSame($rawToken, $tokenRecord->tokenHash());
        self::assertSame(64, strlen($tokenRecord->tokenHash()));

        $client->request('GET', '/recuperar-contrasena/' . $rawToken);
        self::assertResponseIsSuccessful();

        $resetCrawler = $client->getCrawler();
        $resetForm = $resetCrawler->selectButton('Cambiar contraseña')->form([
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);
        $client->submit($resetForm);

        self::assertResponseRedirects('/es/acceder');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-success[role="status"]', 'Tu contraseña se ha actualizado.');

        $client->request('GET', '/recuperar-contrasena/' . $rawToken);
        self::assertResponseStatusCodeSame(410);

        $loginCrawler = $client->request('GET', '/es/acceder');
        $loginForm = $loginCrawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'new-password-123',
        ]);
        $client->submit($loginForm);
        self::assertResponseRedirects('/es');
    }

    public function testPasswordResetForTwoFactorAccountRequiresSecondFactor(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $user = $this->createUser('reset-2fa-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $secret = $totp->generateSecret();
        $user->enableTwoFactor($cipher->encrypt($secret), []);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $token = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));

        $crawler = $client->request('GET', '/recuperar-contrasena/' . $token);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Código TOTP o de recuperación', (string) $client->getResponse()->getContent());

        $form = $crawler->selectButton('Cambiar contraseña')->form([
            'second_factor' => '000000',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);

        $crawler = $client->request('GET', '/recuperar-contrasena/' . $token);
        $form = $crawler->selectButton('Cambiar contraseña')->form([
            'second_factor' => $totp->code($secret, intdiv(time(), 30)),
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/es/acceder');
        $client->request('GET', '/recuperar-contrasena/' . $token);
        self::assertResponseStatusCodeSame(410);
    }

    public function testPasswordResetFieldErrorsAndRateLimitRetainRecoveryFormWithoutSecrets(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('reset-fields-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');
        $secret = static::getContainer()->get(TotpService::class)->generateSecret();
        $user->enableTwoFactor(static::getContainer()->get(TwoFactorSecretCipher::class)->encrypt($secret), []);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $token = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $path = '/recuperar-contrasena/' . $token;

        foreach ([
            ['short', 'short', 'new-password'],
            ['long-password-one', 'long-password-two', 'password-confirmation'],
        ] as [$password, $confirmation, $field]) {
            $form = $client->request('GET', $path)->selectButton('Cambiar contraseña')->form();
            $form->disableValidation();
            $client->submit($form, ['password' => $password, 'password_confirmation' => $confirmation, 'second_factor' => '000000']);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('#' . $field . '[aria-invalid="true"][aria-describedby="password-reset-error"]');
            self::assertCount(1, $client->getCrawler()->filter('form.auth-form [aria-invalid="true"]'));
            foreach (['new-password', 'password-confirmation', 'second-factor'] as $id) {
                self::assertNull($client->getCrawler()->filter('#' . $id)->attr('value'));
            }
        }

        // The token remains unused and invalid submissions continue consuming the existing limiter.
        for ($i = 0; $i < 4; ++$i) {
            $form = $client->request('GET', $path)->selectButton('Cambiar contraseña')->form();
            $form->disableValidation();
            $client->submit($form, ['password' => 'short', 'password_confirmation' => 'short', 'second_factor' => '000000']);
            self::assertResponseStatusCodeSame($i < 3 ? 422 : 429);
        }
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSelectorTextContains('#password-reset-error', 'espera');
        self::assertSelectorNotExists('form.auth-form [aria-invalid="true"]');
        self::assertNotNull($service->findUser(UserSecurityTokenType::PasswordReset, $token));
    }

    public function testTokenBearingRoutesDoNotSendReferrerInformation(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('headers-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $passwordToken = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));

        $client->request('GET', '/recuperar-contrasena/' . $passwordToken);

        self::assertResponseIsSuccessful();
        self::assertSame('no-referrer', $client->getResponse()->headers->get('Referrer-Policy'));

        $user->markEmailUnverified();
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $verificationToken = $service->issue($user, UserSecurityTokenType::EmailVerification, new DateInterval('PT1H'));

        $client->request('GET', '/verificar-email/' . $verificationToken);

        self::assertResponseIsSuccessful();
        self::assertSame('no-referrer', $client->getResponse()->headers->get('Referrer-Policy'));
    }

    public function testExpiredPasswordResetTokenIsRejected(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('expired-' . bin2hex(random_bytes(4)) . '@example.test', 'old-password-123');
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $token = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT0S'));

        $client->request('GET', '/recuperar-contrasena/' . $token);

        self::assertResponseStatusCodeSame(410);
    }

    public function testFailedTokenReplacementPreservesPreviouslyIssuedToken(): void
    {
        static::createClient();
        $user = $this->createUser('token-rollback-' . bin2hex(random_bytes(5)) . '@example.test', 'old-password-123');
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $oldToken = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_reject_token_replacement() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic token replacement rollback'; END; $$
            SQL);
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER test_token_replacement_failure BEFORE INSERT ON user_security_token FOR EACH ROW WHEN (NEW.user_id = '%s'::uuid) EXECUTE FUNCTION test_reject_token_replacement()",
            $user->id(),
        ));

        try {
            try {
                $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
                self::fail('Expected the synthetic insert failure.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('synthetic token replacement rollback', $exception->getMessage());
            }
            self::assertSame(1, (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM user_security_token WHERE token_hash = :hash AND revoked_at IS NULL AND used_at IS NULL',
                ['hash' => hash('sha256', $oldToken)],
            ));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_token_replacement_failure ON user_security_token');
            $connection->executeStatement('DROP FUNCTION test_reject_token_replacement()');
        }
    }

    public function testInactiveAccountCannotConsumePreviouslyIssuedToken(): void
    {
        static::createClient();
        $user = $this->createUser('token-inactive-' . bin2hex(random_bytes(5)) . '@example.test', 'old-password-123');
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $token = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->getConnection()->executeStatement('UPDATE app_user SET is_active = FALSE WHERE id = :id', ['id' => $user->id()]);
        self::assertNull($service->consume(UserSecurityTokenType::PasswordReset, $token, static function (): void {
            self::fail('Inactive account must not be modified by a token.');
        }));
        self::assertNull($service->findUser(UserSecurityTokenType::PasswordReset, $token));
        self::assertFalse($service->isUsable(UserSecurityTokenType::PasswordReset, $token));
    }

    public function testTokenIssuanceRejectsStaleAccountIdentity(): void
    {
        static::createClient();
        $user = $this->createUser('token-stale-' . bin2hex(random_bytes(5)) . '@example.test', 'old-password-123');
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->getConnection()->executeStatement(
            'UPDATE app_user SET email = :email, session_version = session_version + 1 WHERE id = :id',
            ['email' => 'changed-' . bin2hex(random_bytes(5)) . '@example.test', 'id' => $user->id()],
        );

        self::assertNull($service->tryIssue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H')));
        self::assertSame(0, (int) $manager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM user_security_token WHERE user_id = :id',
            ['id' => $user->id()],
        ));
    }

    public function testTokenConsumptionUsesCurrentSecondFactorState(): void
    {
        static::createClient();
        $user = $this->createUser('token-fresh-' . bin2hex(random_bytes(5)) . '@example.test', 'old-password-123');
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $token = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->getConnection()->executeStatement(
            'UPDATE app_user SET two_factor_enabled = TRUE, session_version = session_version + 1 WHERE id = :id',
            ['id' => $user->id()],
        );

        $consumed = $service->consume(UserSecurityTokenType::PasswordReset, $token, static function (UserRecord $current): void {
            self::assertTrue($current->isTwoFactorEnabled(), 'Mutation must see the latest second-factor state under the owner lock.');
        });
        self::assertNotNull($consumed);
    }

    public function testRecoveryCodeIsConsumedOnlyWithSuccessfulPasswordReset(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('reset-code-' . bin2hex(random_bytes(5)) . '@example.test', 'old-password-123');
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $code = 'ABCDE-12345';
        $user->enableTwoFactor($cipher->encrypt($totp->generateSecret()), [password_hash($code, PASSWORD_DEFAULT)]);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $token = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));

        $crawler = $client->request('GET', '/recuperar-contrasena/' . $token);
        $client->submit($crawler->selectButton('Cambiar contraseña')->form([
            'second_factor' => $code,
            'password' => 'short',
            'password_confirmation' => 'short',
        ]));
        self::assertResponseStatusCodeSame(422);

        $crawler = $client->request('GET', '/recuperar-contrasena/' . $token);
        $client->submit($crawler->selectButton('Cambiar contraseña')->form([
            'second_factor' => $code,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]));
        self::assertResponseRedirects('/es/acceder');

        $user = static::getContainer()->get(EntityManagerInterface::class)->find(UserRecord::class, $user->id());
        self::assertInstanceOf(UserRecord::class, $user);
        $service = static::getContainer()->get(UserSecurityTokenService::class);
        $nextToken = $service->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $crawler = $client->request('GET', '/recuperar-contrasena/' . $nextToken);
        $client->submit($crawler->selectButton('Cambiar contraseña')->form([
            'second_factor' => $code,
            'password' => 'another-password-123',
            'password_confirmation' => 'another-password-123',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($service->isUsable(UserSecurityTokenType::PasswordReset, $nextToken));
    }

    private function createUser(string $email, string $password): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
        $hasher = static::getContainer()->get(\Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface::class);
        $user->changePasswordHash($hasher->hashPassword($user, $password));
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
