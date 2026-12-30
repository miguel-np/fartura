<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class LoginPrivacyTest extends FunctionalWebTestCase
{
    public function testWrongPasswordForMissingAndVerifiedAccountsIsGeneric(): void
    {
        $client = static::createClient();
        $verified = $this->user();
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        foreach (['missing-' . bin2hex(random_bytes(6)) . '@example.test', $verified->email()] as $email) {
            $this->login($client, $email, 'incorrect-password');
            self::assertSelectorTextContains('#login-error', 'El correo o la contraseña no son correctos.');
        }
    }

    public function testUnverifiedAccountStatusRequiresCorrectPassword(): void
    {
        $client = static::createClient();
        $user = $this->user();
        $user->markEmailUnverified();
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->login($client, $user->email(), 'incorrect-password');
        self::assertSelectorTextContains('#login-error', 'El correo o la contraseña no son correctos.');

        $this->login($client, $user->email(), 'correct-password');
        self::assertSelectorTextContains('#login-error', 'Verifica tu correo electrónico');
    }

    public function testDisabledAccountStatusRequiresCorrectPassword(): void
    {
        $client = static::createClient();
        $user = $this->user();
        $user->deactivate();
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->login($client, $user->email(), 'incorrect-password');
        self::assertSelectorTextContains('#login-error', 'El correo o la contraseña no son correctos.');

        $this->login($client, $user->email(), 'correct-password');
        self::assertSelectorTextContains('#login-error', 'No puedes acceder con esta cuenta');
    }

    private function login(KernelBrowser $client, string $email, string $password): void
    {
        $crawler = $client->request('GET', '/es/acceder');
        $client->submit($crawler->selectButton('Acceder')->form([
            '_username' => $email,
            '_password' => $password,
        ]));
        self::assertResponseRedirects('/es/acceder');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function user(): UserRecord
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'login-privacy-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash('correct-password', PASSWORD_BCRYPT),
        );
        $manager->persist($user);

        return $user;
    }
}
