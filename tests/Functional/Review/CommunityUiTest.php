<?php

declare(strict_types=1);

namespace App\Tests\Functional\Review;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class CommunityUiTest extends WebTestCase
{
    public function testUserCanToggleFavoriteAndSubmitReviewFromRecipePage(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/receitas/' . $slug);
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('☆ Guardar en favoritos')->form();
        $client->submit($form);
        self::assertResponseRedirects('/receitas/' . $slug, 303);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $favorite = $connection->fetchOne(
            'SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $user->id(), 'recipe' => $recipeId],
        );
        self::assertSame(1, (int) $favorite);

        $client->request('GET', '/favoritos');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Receta comunitaria', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/receitas/' . $slug);
        $form = $crawler->selectButton('Enviar opinión')->form([
            'rating' => '5',
            'body' => 'Excelente receta.',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/receitas/' . $slug, 303);

        $review = $connection->fetchAssociative(
            'SELECT rating, status FROM recipe_review WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $user->id(), 'recipe' => $recipeId],
        );

        self::assertNotFalse($review);
        self::assertSame(5, (int) $review['rating']);
        self::assertSame('pending', $review['status']);
    }

    public function testUserCanCreateCollection(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/colecciones');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Crear colección')->form([
            'name' => 'Cenas de diario',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/colecciones', 303);

        $client->followRedirect();
        self::assertStringContainsString('Cenas de diario', (string) $client->getResponse()->getContent());
    }

    public function testAnonymousUserIsRedirectedFromFavorites(): void
    {
        $client = static::createClient();

        $client->request('GET', '/favoritos');

        self::assertResponseRedirects('/login');
    }

    private function givenUser(): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'community-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
        );
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /** @return array{string, string} */
    private function givenPublishedRecipe(UserRecord $user): array
    {
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $recipeId = Uuid::v7()->toRfc4122();
        $slug = 'community-' . substr(str_replace('-', '', $recipeId), 0, 10);

        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => $slug,
            'author_id' => $user->id(),
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => 'Receta comunitaria',
            'description' => 'Descripción.',
        ]);

        return [$recipeId, $slug];
    }
}
