<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class CommunitySecurityTest extends FunctionalWebTestCase
{
    public function testCommunityMutationRequiresCsrfToken(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('csrf-' . bin2hex(random_bytes(6)) . '@example.test');

        $client->loginUser($user);
        $client->request('POST', '/api/community/collections', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['name' => 'CSRF test'], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(401);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('authentication_required', $payload['error']['code']);
    }

    public function testCommunityMutationsAreRateLimited(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('rate-' . bin2hex(random_bytes(6)) . '@example.test');

        $client->loginUser($user);
        $client->request('GET', '/');

        $token = $this->csrfToken($client, 'community_collection');

        for ($i = 0; $i < 30; ++$i) {
            $client->request(
                'POST',
                '/api/community/collections',
                server: [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_X_CSRF_TOKEN' => $token,
                ],
                content: json_encode(['name' => 'Rate test ' . $i], JSON_THROW_ON_ERROR),
            );
            self::assertResponseStatusCodeSame(201);
        }

        $client->request(
            'POST',
            '/api/community/collections',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $token,
            ],
            content: json_encode(['name' => 'Rate test exceeded'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(429);
    }

    private function createUser(string $email): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
        static::getContainer()->get(EntityManagerInterface::class)->persist($user);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }
    private function csrfToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/' . $id, $token);
        $session->save();

        return $token;
    }
}
