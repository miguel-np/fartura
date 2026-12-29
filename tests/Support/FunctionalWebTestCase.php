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
    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        // Keep Redis-backed IP limits active while isolating unrelated clients.
        $server['REMOTE_ADDR'] ??= '2001:db8::' . implode(':', str_split(bin2hex(random_bytes(8)), 4));

        return parent::createClient($options, $server);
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
