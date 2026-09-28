<?php

declare(strict_types=1);

namespace App\Tests\Functional\Production;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ReleaseFlowTest extends WebTestCase
{
    public function testEditorCanCreatePublishAndReadRecipe(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $email = 'ci-' . bin2hex(random_bytes(6)) . '@example.test';
        $password = 'correct-password-' . bin2hex(random_bytes(6));
        $slug = 'ci-release-' . bin2hex(random_bytes(6));
        $title = 'CI Release Recipe ' . bin2hex(random_bytes(4));

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            $email,
            'placeholder',
            ['ROLE_ADMIN'],
        );
        $user->changePasswordHash(password_hash($password, PASSWORD_BCRYPT));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $email,
            '_password' => $password,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/');
        $client->followRedirect();

        $requestStack = static::getContainer()->get(RequestStack::class);
        $csrfTokenManager = static::getContainer()->get(CsrfTokenManagerInterface::class);
        $requestStack->push($client->getRequest());
        $createCsrfToken = $csrfTokenManager->getToken('editor_recipe_create')->getValue();
        $requestStack->pop();
        $client->getRequest()->getSession()->save();

        $client->request(
            'POST',
            '/api/editor/recipes',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $createCsrfToken,
            ],
            content: json_encode([
                'title' => $title,
                'slug' => $slug,
                'description' => 'Release smoke recipe.',
                'prepMinutes' => 10,
                'cookMinutes' => 20,
                'servings' => 4,
                'difficulty' => 'easy',
                'ingredients' => [
                    [
                        'reference' => 'patata',
                        'quantity' => '500',
                        'unit' => 'g',
                    ],
                ],
                'steps' => [
                    [
                        'instruction' => 'Cocinar hasta que esté listo.',
                        'durationSeconds' => 1800,
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(201);
        $created = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('draft', $created['status']);
        self::assertArrayHasKey('id', $created);
        $recipeId = (string) $created['id'];

        $requestStack = static::getContainer()->get(RequestStack::class);
        $csrfTokenManager = static::getContainer()->get(CsrfTokenManagerInterface::class);
        $requestStack->push($client->getRequest());
        $publishCsrfToken = $csrfTokenManager->getToken('editorial_recipe_publish')->getValue();
        $requestStack->pop();
        $client->getRequest()->getSession()->save();

        $client->request(
            'POST',
            '/api/editor/recipes/' . $recipeId . '/publish',
            server: [
                'HTTP_X_CSRF_TOKEN' => $publishCsrfToken,
            ],
        );
        self::assertResponseIsSuccessful();
        $published = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('published', $published['status']);

        $client->request('GET', '/receitas/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, $client->getResponse()->getContent());
        self::assertStringContainsString('application/ld+json', $client->getResponse()->getContent());

        $client->request(
            'GET',
            '/buscar?q=' . rawurlencode($title),
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        self::assertResponseIsSuccessful();
        $search = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($title, $search['results'][0]['title'] ?? null);

        $requestStack = static::getContainer()->get(RequestStack::class);
        $csrfTokenManager = static::getContainer()->get(CsrfTokenManagerInterface::class);
        $requestStack->push($client->getRequest());
        $favoriteCsrfToken = $csrfTokenManager->getToken('community_favorite')->getValue();
        $requestStack->pop();
        $client->getRequest()->getSession()->save();

        $client->request('POST', '/api/community/favorites/' . $recipeId, server: ['HTTP_X_CSRF_TOKEN' => $favoriteCsrfToken]);
        self::assertResponseIsSuccessful();
        $favorite = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($favorite['favorite']);

        $requestStack = static::getContainer()->get(RequestStack::class);
        $csrfTokenManager = static::getContainer()->get(CsrfTokenManagerInterface::class);
        $requestStack->push($client->getRequest());
        $reviewCsrfToken = $csrfTokenManager->getToken('community_review')->getValue();
        $requestStack->pop();
        $client->getRequest()->getSession()->save();

        $client->request(
            'POST',
            '/api/community/reviews/' . $recipeId,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $reviewCsrfToken,
            ],
            content: json_encode([
                'rating' => 5,
                'body' => 'Smoke review.',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(201);
        $review = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('pending', $review['status']);
    }
}
