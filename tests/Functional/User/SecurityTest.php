<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class SecurityTest extends FunctionalWebTestCase
{
    public function testAnonymousUserCannotAccessAdminRoute(): void
    {
        $client = static::createClient();

        $client->request('GET', '/es/admin');

        self::assertResponseRedirects('/es/acceder');
    }

    public function testAdminCanAuthenticateAndAccessProtectedRoute(): void
    {
        $client = static::createClient();

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'admin-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            ['ROLE_ADMIN'],
        );

        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $secret = $totp->generateSecret();
        $user->enableTwoFactor($cipher->encrypt($secret), [password_hash('AAAAA-BBBBB', PASSWORD_DEFAULT)]);

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->refresh($user);
        self::assertTrue($user->isTwoFactorEnabled());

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

        $crawler = $client->request('GET', '/es/admin');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Panel de administración', $crawler->filterXPath('//h1')->text());
    }

    public function testLoginResponseContainsSecurityHeaders(): void
    {
        $client = static::createClient();

        $client->request('GET', '/es/acceder');

        self::assertSame('nosniff', $client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $client->getResponse()->headers->get('Referrer-Policy'));
        self::assertNotNull($client->getResponse()->headers->get('Content-Security-Policy'));
    }
}
