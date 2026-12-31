<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class FunctionalWebTestCase extends WebTestCase
{
    /** @var array{env:?string, server:?string}|null */
    private ?array $previousPublisherConfiguration = null;

    protected function designatePublisher(UserRecord $user): void
    {
        $this->previousPublisherConfiguration ??= [
            'env' => $_ENV['FARTURA_PUBLISHER_USER_ID'] ?? null,
            'server' => $_SERVER['FARTURA_PUBLISHER_USER_ID'] ?? null,
        ];
        $_ENV['FARTURA_PUBLISHER_USER_ID'] = $user->id();
        $_SERVER['FARTURA_PUBLISHER_USER_ID'] = $user->id();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (null === $this->previousPublisherConfiguration) {
            return;
        }
        if (null === $this->previousPublisherConfiguration['env']) {
            unset($_ENV['FARTURA_PUBLISHER_USER_ID']);
        } else {
            $_ENV['FARTURA_PUBLISHER_USER_ID'] = $this->previousPublisherConfiguration['env'];
        }
        if (null === $this->previousPublisherConfiguration['server']) {
            unset($_SERVER['FARTURA_PUBLISHER_USER_ID']);
        } else {
            $_SERVER['FARTURA_PUBLISHER_USER_ID'] = $this->previousPublisherConfiguration['server'];
        }
        $this->previousPublisherConfiguration = null;
    }

    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        // Keep Redis-backed IP limits active while isolating unrelated clients.
        $server['REMOTE_ADDR'] ??= '2001:db8::' . implode(':', str_split(bin2hex(random_bytes(8)), 4));

        return parent::createClient($options, $server);
    }

    /** @param 'upload'|'cover' $action */
    protected function editorialMediaToken(KernelBrowser $client, string $action): string
    {
        $client->request('GET', '/api/editor/media/csrf');
        self::assertResponseIsSuccessful();
        $tokens = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsString($tokens[$action]);
        self::assertNotSame('', $tokens[$action]);

        return $tokens[$action];
    }

    protected function loginVerifiedAdmin(KernelBrowser $client, UserRecord $admin): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $admin = $manager->find(UserRecord::class, $admin->id());
        self::assertInstanceOf(UserRecord::class, $admin);
        self::assertTrue($admin->isAdmin());
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $secret = $totp->generateSecret();
        $admin->enableTwoFactor($cipher->encrypt($secret), []);
        $manager->flush();
        self::assertTrue((bool) $manager->getConnection()->fetchOne('SELECT two_factor_enabled FROM app_user WHERE id = :id', ['id' => $admin->id()]));

        // The password-authenticated fixture still completes the real second-factor challenge.
        $client->loginUser($admin);
        $crawler = $client->request('GET', '/admin/2fa/verify');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('form.auth-form')->form([
            'code' => $totp->code($secret, intdiv(time(), 30)),
        ]));
        self::assertResponseRedirects('/admin');
    }
}
