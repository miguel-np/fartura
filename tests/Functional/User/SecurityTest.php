<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityTest extends WebTestCase
{
    public function testAnonymousUserCannotAccessAdminRoute(): void
    {
        $client = static::createClient();

        $client->request('GET', '/admin');

        self::assertResponseRedirects('/login');
    }

    public function testAdminCanAuthenticateAndAccessProtectedRoute(): void
    {
        $client = static::createClient();

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'admin-'.bin2hex(random_bytes(4)).'@example.test',
            'placeholder',
            ['ROLE_ADMIN'],
        );

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->changePasswordHash($hasher->hashPassword($user, 'correct-password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);

        $client->submit($form);

        self::assertResponseRedirects('/admin');

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('ok', $client->getResponse()->getContent());
    }

    public function testLoginResponseContainsSecurityHeaders(): void
    {
        $client = static::createClient();

        $client->request('GET', '/login');

        self::assertSame('nosniff', $client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $client->getResponse()->headers->get('Referrer-Policy'));
        self::assertNotNull($client->getResponse()->headers->get('Content-Security-Policy'));
    }
}
