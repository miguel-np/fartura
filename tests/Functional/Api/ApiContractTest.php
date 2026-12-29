<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\Uid\Uuid;

final class ApiContractTest extends FunctionalWebTestCase
{
    public function testUnauthenticatedApiRequestReturnsJsonInsteadOfLoginRedirect(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/editor/media');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('content-type', 'application/json');
        $payload = $this->jsonResponse($client);
        self::assertSame('authentication_required', $payload['error']['code']);
        self::assertSame('Necesitas iniciar sesión para continuar.', $payload['error']['message']);
    }

    public function testApiErrorMessagesFollowTheNegotiatedLanguage(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/editor/media', server: ['HTTP_ACCEPT_LANGUAGE' => 'gl']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('content-language', 'gl');
        self::assertStringContainsString('Accept-Language', (string) $client->getResponse()->headers->get('Vary'));
        $payload = $this->jsonResponse($client);
        self::assertSame('Precisas iniciar sesión para continuar.', $payload['error']['message']);
    }

    public function testMediaUploadRequiresEditorialRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenUser());
        $client->request('POST', '/api/editor/media');

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/json');
    }

    public function testMediaValidationUsesStableErrorEnvelope(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenUser(['ROLE_EDITOR']));
        $client->request('POST', '/api/editor/media');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('content-type', 'application/json');
        $payload = $this->jsonResponse($client);
        self::assertSame('validation_failed', $payload['error']['code']);
        self::assertSame('Selecciona un archivo de imagen válido para continuar.', $payload['error']['message']);
    }

    public function testRecipeCoverErrorsUseStableEnvelope(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenUser(['ROLE_EDITOR']));
        $client->request('PUT', '/api/editor/recipes/not-a-uuid/cover');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('content-type', 'application/json');
        $payload = $this->jsonResponse($client);
        self::assertSame('not_found', $payload['error']['code']);
        self::assertSame('No hemos encontrado esa receta o ya no está disponible.', $payload['error']['message']);
    }

    public function testInvalidCommunityPayloadReturnsStableValidationContract(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->givenUser());
        $csrf = $this->csrfToken($client, 'community_collection');

        $client->request(
            'POST',
            '/api/community/collections',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf,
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
        $csrf = $this->csrfToken($client, 'community_collection');

        $client->request(
            'POST',
            '/api/community/collections',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf,
            ],
            content: '{"name":',
        );

        self::assertResponseStatusCodeSame(400);
        $payload = $this->jsonResponse($client);

        self::assertSame('invalid_json', $payload['error']['code']);
        self::assertSame('El contenido de la solicitud no tiene un formato JSON válido.', $payload['error']['message']);
        self::assertStringNotContainsString('NotEncodableValueException', (string) $client->getResponse()->getContent());
    }

    public function testRecipeApiDerivesUniqueSlugsAndIgnoresClientProvidedSlug(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->givenUser(['ROLE_EDITOR']));
        $csrf = $this->csrfToken($client, 'editor_recipe_create');
        $title = 'Tarta de manzana API ' . bin2hex(random_bytes(4));
        $request = [
            'title' => $title,
            'slug' => 'custom-slug-must-be-ignored',
            'ingredients' => [
                ['reference' => 'manzana', 'quantity' => '2', 'unit' => 'ud'],
            ],
            'steps' => [
                ['instruction' => 'Cortar y hornear.'],
            ],
        ];
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $csrf,
        ];

        $client->request(
            'POST',
            '/api/editor/recipes',
            server: $headers,
            content: json_encode($request, JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(201);
        $first = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $baseSlug = (new \Symfony\Component\String\Slugger\AsciiSlugger('es'))->slug($title)->lower()->toString();
        self::assertSame($baseSlug, $first['slug']);
        self::assertNotSame('custom-slug-must-be-ignored', $first['slug']);

        $client->request(
            'POST',
            '/api/editor/recipes',
            server: $headers,
            content: json_encode($request, JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(201);
        $second = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame($first['slug'], $second['slug']);
        self::assertSame(
            $first['slug'] . '-' . substr(str_replace('-', '', (string) $second['id']), -8),
            $second['slug'],
        );
    }

    public function testRecipeApiRejectsInvalidQuantityWithLocalizedValidationResponse(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->givenUser(['ROLE_EDITOR']));
        $title = 'Cantidad inválida API ' . bin2hex(random_bytes(6));
        $client->request(
            'POST',
            '/api/editor/recipes',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'editor_recipe_create')],
            content: json_encode(['title' => $title, 'ingredients' => [['reference' => 'harina', 'quantity' => 'no-numérico']]], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $this->jsonResponse($client)['error']['code']);
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM recipe_version WHERE title = :title',
            ['title' => $title],
        ));
    }

    public function testTranslationApiRejectsNumericTextWithoutPersisting(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $editor = $this->givenUser(['ROLE_EDITOR']);
        $client->loginUser($editor);
        $recipeId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe', ['id' => $recipeId, 'slug' => 'translation-api-' . $recipeId, 'author_id' => $editor->getUserId()]);
        $connection->insert('recipe_version', ['id' => Uuid::v7()->toRfc4122(), 'recipe_id' => $recipeId, 'version_number' => 1, 'status' => 'draft', 'title' => 'Base draft']);
        $client->request('PUT', '/api/editor/recipes/' . $recipeId . '/translations/gl', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'editor_recipe_translation_save'),
        ], content: json_encode(['title' => 123, 'ingredients' => [], 'steps' => []], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $this->jsonResponse($client)['error']['code']);
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM recipe_localization WHERE recipe_id = :id AND locale = 'gl'", ['id' => $recipeId]));
    }

    private function csrfToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getSession();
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

    /** @param list<string> $roles */
    private function givenUser(array $roles = []): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'api-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            $roles,
        );
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
