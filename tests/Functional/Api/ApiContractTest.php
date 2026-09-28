<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\Uid\Uuid;

final class ApiContractTest extends WebTestCase
{
    public function testInvalidCommunityPayloadReturnsStableValidationContract(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->givenUser());
        $client->request('GET', '/');
        $csrf = $this->csrfToken($client, 'community_collection');

        $client->request(
            'POST',
            '/api/community/collections',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf->getValue(),
            ],
            content: json_encode(['name' => ''], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('content-type', 'application/json');
        $payload = $this->jsonResponse($client);

        self::assertSame('validation_failed', $payload['error']['code']);
        self::assertArrayHasKey('fields', $payload['error']);
        self::assertArrayHasKey('name', $payload['error']['fields']);
    }

    public function testMalformedJsonReturnsBadRequestWithoutInternalDetails(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->givenUser());
        $client->request('GET', '/');
        $csrf = $this->csrfToken($client, 'community_collection');

        $client->request(
            'POST',
            '/api/community/collections',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf->getValue(),
            ],
            content: '{"name":',
        );

        self::assertResponseStatusCodeSame(400);
        $payload = $this->jsonResponse($client);

        self::assertSame('invalid_json', $payload['error']['code']);
        self::assertSame('Request body contains invalid JSON.', $payload['error']['message']);
        self::assertStringNotContainsString('NotEncodableValueException', (string) $client->getResponse()->getContent());
    }

    public function testMissingCsrfReturnsStableForbiddenContract(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->givenUser());
        $client->request('GET', '/');
        $csrf = $this->csrfToken($client, 'community_collection');

        $client->request(
            'POST',
            '/api/community/collections',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => 'invalid-token',
            ],
            content: json_encode(['name' => 'Cenas'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(403);
        $payload = $this->jsonResponse($client);

        self::assertSame('forbidden', $payload['error']['code']);
        self::assertSame('You are not allowed to perform this action.', $payload['error']['message']);
        self::assertNotSame('', $csrf);
    }

    public function testInvalidRecipeIdReturnsValidationContract(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        $client->loginUser($user);

        $csrf = static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('editorial_recipe_publish');

        $client->request(
            'POST',
            '/api/editor/recipes/not-a-uuid/publish',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf->getValue(),
            ],
            content: '{}',
        );

        self::assertResponseStatusCodeSame(422);
        $payload = $this->jsonResponse($client);

        self::assertSame('validation_failed', $payload['error']['code']);
        self::assertSame('Recipe id is invalid.', $payload['error']['message']);
    }

    private function csrfToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/' . $id, $token);
        $session->save();

        return $token;
    }

    /**
     * @return array{error: array{code: string, message: string, fields?: array<string, list<string>>}}
     */
    private function jsonResponse(AbstractBrowser $client): array
    {
        /** @var array{error: array{code: string, message: string, fields?: array<string, list<string>>}} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }

    private function givenUser(): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'api-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
        );
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
