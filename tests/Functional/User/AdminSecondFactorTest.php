<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class AdminSecondFactorTest extends FunctionalWebTestCase
{
    #[DataProvider('adminChallenges')]
    public function testAdminCannotBypassMandatorySecondFactor(bool $configured, string $challenge): void
    {
        $client = static::createClient();
        $user = $this->createAdmin($configured, true);
        $this->designatePublisher($user);
        $this->login($client, $user, $challenge);

        foreach (['/es/admin', '/gl/admin', '/es/perfil'] as $path) {
            $client->request('GET', $path);
            self::assertResponseRedirects($challenge);
        }

        $client->request('GET', '/api/editor/media/csrf');
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/json');

        $client->request('POST', '/api/editor/media');
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/json');
    }

    /** @return iterable<string, array{bool, string}> */
    public static function adminChallenges(): iterable
    {
        yield 'setup required' => [false, '/admin/2fa/setup'];
        yield 'verification required' => [true, '/admin/2fa/verify'];
    }

    public function testAdminEnrollmentRequiresCurrentPassword(): void
    {
        $client = static::createClient();
        $user = $this->createAdmin(false);
        $this->login($client, $user, '/admin/2fa/setup');
        $crawler = $client->request('GET', '/admin/2fa/setup');
        $secret = $crawler->filter('#two-factor-secret')->text();
        $totp = static::getContainer()->get(TotpService::class);
        $client->submit($crawler->filter('form.auth-form')->form([
            'current_password' => 'incorrect-password',
            'code' => $totp->code($secret, intdiv(time(), 30)),
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertFalse((bool) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT two_factor_enabled FROM app_user WHERE id = :id',
            ['id' => $user->id()],
        ));
    }

    public function testAdminEnrollmentCompletesOnlyWithCurrentPasswordAndValidCode(): void
    {
        $client = static::createClient();
        $user = $this->createAdmin(false);
        $this->login($client, $user, '/admin/2fa/setup');
        $crawler = $client->request('GET', '/admin/2fa/setup');
        $secret = $crawler->filter('#two-factor-secret')->text();
        $totp = static::getContainer()->get(TotpService::class);
        $client->submit($crawler->filter('form.auth-form')->form([
            'current_password' => 'correct-password',
            'code' => $totp->code($secret, intdiv(time(), 30)),
        ]));
        self::assertResponseIsSuccessful();
        self::assertCount(10, $client->getCrawler()->filter('.auth-code-list li'));
        self::assertTrue((bool) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT two_factor_enabled FROM app_user WHERE id = :id',
            ['id' => $user->id()],
        ));
        $client->request('GET', '/es/admin');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/gl/admin');
        self::assertResponseIsSuccessful();
    }

    public function testAdminChallengeEnforcesAttemptLimit(): void
    {
        $client = static::createClient();
        $user = $this->createAdmin(true);
        $this->login($client, $user, '/admin/2fa/verify');

        for ($i = 0; $i < 6; ++$i) {
            $crawler = $client->request('GET', '/admin/2fa/verify');
            $client->submit($crawler->filter('form.auth-form')->form(['code' => 'not-a-code']));
            self::assertResponseStatusCodeSame($i < 5 ? 422 : 429);
            if ($i < 5) {
                self::assertSelectorExists('#code[aria-invalid="true"]');
            }
        }
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSelectorNotExists('form.auth-form [aria-invalid="true"]');
    }

    public function testAdminEnrollmentErrorsIdentifyOnlyTheAffectedFieldAndRetainTheLimit(): void
    {
        $client = static::createClient();
        $user = $this->createAdmin(false);
        $this->login($client, $user, '/admin/2fa/setup');
        for ($i = 0; $i < 6; ++$i) {
            $crawler = $client->request('GET', '/admin/2fa/setup');
            $client->submit($crawler->filter('form.auth-form')->form(['current_password' => 'wrong-password', 'code' => '000000']));
            self::assertResponseStatusCodeSame($i < 5 ? 422 : 429);
            self::assertNull($client->getCrawler()->filter('#current-password')->attr('value'));
            self::assertNull($client->getCrawler()->filter('#code')->attr('value'));
            if ($i < 5) {
                self::assertSelectorExists('#current-password[aria-invalid="true"]');
                self::assertSelectorNotExists('#code[aria-invalid="true"]');
            }
        }
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSelectorNotExists('form.auth-form [aria-invalid="true"]');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    private function createAdmin(bool $configured, bool $publisher = false): UserRecord
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'admin-challenge-' . bin2hex(random_bytes(5)) . '@example.test',
            password_hash('correct-password', PASSWORD_BCRYPT),
            $publisher ? ['ROLE_ADMIN', 'ROLE_EDITOR'] : ['ROLE_ADMIN'],
        );
        if ($configured) {
            $totp = static::getContainer()->get(TotpService::class);
            $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
            $user->enableTwoFactor($cipher->encrypt($totp->generateSecret()), []);
        }
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function login(KernelBrowser $client, UserRecord $user, string $challenge): void
    {
        $crawler = $client->request('GET', '/es/acceder');
        $client->submit($crawler->selectButton('Acceder')->form([
            '_username' => $user->email(),
            '_password' => 'correct-password',
        ]));
        self::assertResponseRedirects($challenge);
    }
}
