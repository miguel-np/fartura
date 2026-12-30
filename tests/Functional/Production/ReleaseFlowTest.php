<?php

declare(strict_types=1);

namespace App\Tests\Functional\Production;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ReleaseFlowTest extends FunctionalWebTestCase
{
    public function testEditorCanCreatePublishAndReadRecipe(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $email = 'ci-' . bin2hex(random_bytes(6)) . '@example.test';
        $password = 'correct-password-' . bin2hex(random_bytes(6));
        $title = 'CI Release Recipe ' . bin2hex(random_bytes(4));

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            $email,
            'placeholder',
            ['ROLE_ADMIN', 'ROLE_EDITOR'],
        );
        $user->changePublicDisplayName('Editora de CI');
        $user->changePasswordHash(password_hash($password, PASSWORD_BCRYPT));
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $secret = $totp->generateSecret();
        $user->enableTwoFactor($cipher->encrypt($secret), [password_hash('AAAAA-BBBBB', PASSWORD_DEFAULT)]);

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $this->designatePublisher($user);

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $email,
            '_password' => $password,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/admin/2fa/verify');

        $crawler = $client->request('GET', '/admin/2fa/verify');
        $form = $crawler->selectButton('Verificar')->form([
            '_token' => $crawler->filterXPath('//input[@name="_token"]')->attr('value'),
            'code' => $totp->code($secret, intdiv(time(), 30)),
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/admin');
        $client->followRedirect();

        $createCsrfToken = $this->csrfToken($client, 'editor_recipe_create');

        $client->request(
            'POST',
            '/api/editor/recipes',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $createCsrfToken,
            ],
            content: json_encode([
                'title' => $title,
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
        self::assertIsString($created['slug']);
        $slug = $created['slug'];

        $publishCsrfToken = $this->csrfToken($client, 'editorial_recipe_publish');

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

        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, $client->getResponse()->getContent());
        self::assertStringContainsString('application/ld+json', $client->getResponse()->getContent());

        $client->request(
            'GET',
            '/es/buscar?q=' . rawurlencode($title),
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        self::assertResponseIsSuccessful();
        $search = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($title, $search['results'][0]['title'] ?? null);

        $favoriteCsrfToken = $this->csrfToken($client, 'community_favorite');

        $client->request('POST', '/api/community/favorites/' . $recipeId, server: ['HTTP_X_CSRF_TOKEN' => $favoriteCsrfToken]);
        self::assertResponseIsSuccessful();
        $favorite = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($favorite['favorite']);

        $reviewCsrfToken = $this->csrfToken($client, 'community_review');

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
    private function csrfToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/' . $id, $token);
        $session->save();

        return $token;
    }
}
