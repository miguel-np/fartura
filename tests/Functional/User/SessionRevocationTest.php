<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class SessionRevocationTest extends WebTestCase
{
    public function testPasswordChangeRevokesAuthenticatedSession(): void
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

        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $user->changePasswordHash(password_hash('new-password', PASSWORD_BCRYPT));
        $entityManager->flush();
        $entityManager->clear();
        self::ensureKernelShutdown();

        $client->request('GET', '/admin');

        self::assertResponseRedirects('/login');
    }

    private function authenticateAdmin(KernelBrowser $client, UserRecord $user, string $secret, TotpService $totp): void
    {
        $crawler = $client->request('GET', '/login');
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
