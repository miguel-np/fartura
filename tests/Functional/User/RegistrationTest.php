<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\Tests\Support\InMemoryMailer;
use App\User\Application\Notification\Mailer;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class RegistrationTest extends FunctionalWebTestCase
{
    public function testRegistrationFormIsRendered(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $client->request('GET', '/es/registro');

        self::assertResponseIsSuccessful();
        $crawler = $client->getCrawler();
        self::assertStringContainsString('Crear cuenta', $crawler->filterXPath('//h1')->text());
    }

    public function testUserCanRegisterAndMustVerifyEmail(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();

        $email = 'register-' . bin2hex(random_bytes(4)) . '@example.test';

        $crawler = $client->request('GET', '/es/registro');
        $form = $crawler->selectButton('Crear cuenta')->form([
            'email' => $email,
            'password' => 'a-very-long-password',
        ]);

        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Comprueba tu correo', (string) $client->getResponse()->getContent());

        $user = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(UserRecord::class)
            ->findOneBy(['email' => $email]);

        self::assertNotNull($user);
        self::assertFalse($user->isEmailVerified());
        self::assertSame($email, $mailer->lastMessage()['recipient']);
    }

    public function testRegistrationRejectsShortPassword(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $crawler = $client->request('GET', '/es/registro');
        $form = $crawler->selectButton('Crear cuenta')->form([
            'email' => 'short-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => 'short',
        ]);
        $form->disableValidation();

        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('12 caracteres', (string) $client->getResponse()->getContent());
    }

    public function testRegistrationKeepsDuplicateEmailResponseGeneric(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();
        $email = 'duplicate-' . bin2hex(random_bytes(4)) . '@example.test';

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
        $user->changePasswordHash(password_hash('another-long-password', PASSWORD_BCRYPT));
        $entityManager->persist($user);
        $entityManager->flush();

        $crawler = $client->request('GET', '/es/registro');
        $form = $crawler->selectButton('Crear cuenta')->form([
            'email' => $email,
            'password' => 'a-very-long-password',
        ]);

        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Comprueba tu correo');
        self::assertSame([], $mailer->messages());
        self::assertSame(1, $entityManager->getRepository(UserRecord::class)->count(['email' => $email]));
    }
}
