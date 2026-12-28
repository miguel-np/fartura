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
