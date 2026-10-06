<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\InMemoryMailer;
use App\User\Application\Notification\Mailer;
use App\User\Application\Security\TotpService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

final class AdvancedAccountSecurityTest extends WebTestCase
{
    public function testUserCanEnableTwoFactorAndAuthenticateWithRecoveryCode(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $user = $this->createUser('2fa-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-password');
        $this->login($client, $user);

        $totp = static::getContainer()->get(TotpService::class);
        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/configurar');
        self::assertResponseIsSuccessful();
        preg_match('/<code>([A-Z2-7]+)<\/code>/', (string) $client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);
        $secret = $matches[1];

        $form = $crawler->selectButton('Activar 2FA')->form([
            'current_password' => 'correct-password',
            'code' => $totp->code($secret, intdiv(time(), 30)),
        ]);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Códigos de recuperación', (string) $client->getResponse()->getContent());

        preg_match('/<code>([A-F0-9]{5}-[A-F0-9]{5})<\/code>/', (string) $client->getResponse()->getContent(), $recovery);
        self::assertArrayHasKey(1, $recovery);

        $csrfTokenManager = static::getContainer()->get(\Symfony\Component\Security\Csrf\CsrfTokenManagerInterface::class);
        $logoutToken = $csrfTokenManager->getToken('logout')->getValue();
        $client->request('POST', '/es/salir', ['_csrf_token' => $logoutToken]);
        self::assertResponseRedirects('/es/acceder');

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/es/cuenta/seguridad/2fa/verificar');

        $crawler = $client->request('GET', '/es/cuenta/seguridad/2fa/verificar');
        $form = $crawler->selectButton('Verificar')->form([
            'code' => $recovery[1],
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/es');

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->refresh($user);
        self::assertTrue($user->isTwoFactorEnabled());
    }

    public function testIndividualSessionCanBeRevokedWithoutRevokingAnother(): void
    {
        $clientA = static::createClient();
        $clientA->disableReboot();
        $clientB = new KernelBrowser(self::$kernel);
        $clientB->disableReboot();

        $user = $this->createUser('sessions-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-password');
        $this->login($clientA, $user);
        $this->login($clientB, $user);

        $crawler = $clientA->request('GET', '/es/cuenta/seguridad');
        self::assertResponseIsSuccessful();

        $sessionForms = $crawler->filterXPath('//form[contains(@action, "/sesiones/")]');
        self::assertGreaterThanOrEqual(2, $sessionForms->count());
        $otherSession = $sessionForms->eq(1)->form();
        $clientA->submit($otherSession);
        self::assertResponseRedirects('/es/cuenta/seguridad');

        $clientB->request('GET', '/es');
        self::assertResponseRedirects('/es/acceder');
        $clientA->request('GET', '/es/cuenta/seguridad');
        self::assertResponseIsSuccessful();
    }

    public function testChangingPasswordClosesAllSessions(): void
    {
        $clientA = static::createClient();
        $clientA->disableReboot();
        $clientB = new KernelBrowser(self::$kernel);
        $clientB->disableReboot();

        $user = $this->createUser('password-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-password');
        $this->login($clientA, $user);
        $this->login($clientB, $user);

        $crawler = $clientA->request('GET', '/es/cuenta/seguridad');
        $form = $crawler->filterXPath('//form[contains(@action, "/contrasena")]')->form([
            'current_password' => 'correct-password',
            'new_password' => 'new-correct-password',
            'new_password_confirmation' => 'new-correct-password',
        ]);
        $clientA->submit($form);

        self::assertResponseRedirects('/es/acceder');
        $clientB->request('GET', '/es/cuenta/seguridad');
        self::assertResponseRedirects('/es/acceder');

        $crawler = $clientB->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'new-correct-password',
        ]);
        $clientB->submit($form);
        self::assertResponseRedirects('/es');
    }

    public function testChangingEmailRequiresVerificationAndClosesSessions(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();

        $user = $this->createUser('email-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-password');
        $this->login($client, $user);

        $crawler = $client->request('GET', '/es/cuenta/seguridad');
        $newEmail = 'changed-' . bin2hex(random_bytes(4)) . '@example.test';
        $form = $crawler->filterXPath('//form[contains(@action, "/correo")]')->form([
            'new_email' => $newEmail,
            'current_password' => 'correct-password',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/es/acceder');
        self::assertSame(1, count($mailer->messages()));
        self::assertStringContainsString('nuevo correo', $mailer->lastMessage()['subject']);

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $newEmail,
            '_password' => 'correct-password',
        ]);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('verificar', strtolower((string) $client->getResponse()->getContent()));
    }

    private function createUser(string $email, string $password): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->changePasswordHash($hasher->hashPassword($user, $password));
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function login(KernelBrowser $client, UserRecord $user): void
    {
        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/es');
    }
}
