<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class AbuseProtectionTest extends FunctionalWebTestCase
{
    public function testAnonymousSearchIsRateLimitedByIp(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $ip = '198.51.100.42';

        for ($i = 0; $i < 60; ++$i) {
            $client->request('GET', '/es/buscar/autocomplete', ['q' => 'pan'], server: ['REMOTE_ADDR' => $ip]);
            self::assertResponseIsSuccessful();
        }

        $client->request('GET', '/es/buscar/autocomplete', ['q' => 'pan'], server: ['REMOTE_ADDR' => $ip]);

        self::assertResponseStatusCodeSame(429);
        self::assertNotNull($client->getResponse()->headers->get('Retry-After'));
    }

    public function testSearchCannotBeBypassedByRotatingIpForOneAccount(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('search-' . bin2hex(random_bytes(6)) . '@example.test');

        $client->loginUser($user);

        for ($i = 0; $i < 30; ++$i) {
            $client->request(
                'GET',
                '/es/buscar/autocomplete',
                ['q' => 'pan'],
                server: ['REMOTE_ADDR' => '198.51.100.' . ($i + 1)],
            );
            self::assertResponseIsSuccessful();
        }

        $client->request(
            'GET',
            '/es/buscar/autocomplete',
            ['q' => 'pan'],
            server: ['REMOTE_ADDR' => '198.51.100.31'],
        );

        self::assertResponseStatusCodeSame(429);
        self::assertNotNull($client->getResponse()->headers->get('Retry-After'));
    }

    public function testMediaProcessingIsRateLimitedPerAccount(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser(
            'media-' . bin2hex(random_bytes(6)) . '@example.test',
            ['ROLE_EDITOR'],
        );

        $this->designatePublisher($user);
        $client->loginUser($user);
        $token = $this->editorialMediaToken($client, 'upload');

        for ($i = 0; $i < 5; ++$i) {
            $client->request(
                'POST',
                '/api/editor/media',
                server: [
                    'REMOTE_ADDR' => '198.51.100.' . ($i + 50),
                    'HTTP_X_CSRF_TOKEN' => $token,
                ],
            );
            self::assertResponseStatusCodeSame(422);
        }

        $client->request(
            'POST',
            '/api/editor/media',
            server: ['REMOTE_ADDR' => '198.51.100.55'],
        );

        self::assertResponseStatusCodeSame(429);
        self::assertSame(
            'rate_limited',
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['code'],
        );
        self::assertNotNull($client->getResponse()->headers->get('Retry-After'));
    }

    public function testEditorialAndAdministrativeWritesShareGlobalMutationBudget(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser(
            'admin-' . bin2hex(random_bytes(6)) . '@example.test',
            ['ROLE_ADMIN'],
        );

        $this->loginVerifiedAdmin($client, $user);

        // The second-factor POST has already consumed one of the shared mutation slots.
        for ($i = 0; $i < 29; ++$i) {
            $client->request(
                'POST',
                '/es/admin/opiniones/not-used/moderar',
                server: [
                    'REMOTE_ADDR' => '198.51.100.' . ($i + 80),
                ],
            );
            self::assertResponseStatusCodeSame(403);
        }

        $client->request(
            'POST',
            '/es/admin/opiniones/not-used/moderar',
            server: ['REMOTE_ADDR' => '198.51.100.110'],
        );

        self::assertResponseStatusCodeSame(429);
        self::assertNotNull($client->getResponse()->headers->get('Retry-After'));
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $email, array $roles = []): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder', $roles);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
