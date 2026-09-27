<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class HomeTest extends WebTestCase
{
    public function testHomeListsPublishedRecipes(): void
    {
        $client = static::createClient();

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'home-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $recipeId = Uuid::v7()->toRfc4122();
        $title = 'Filloas ' . substr(str_replace('-', '', $recipeId), 0, 8);
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'home-' . substr(str_replace('-', '', $recipeId), 0, 10),
            'author_id' => $userId,
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => $title,
            'description' => 'Receta tradicional gallega.',
        ]);

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
    }

    public function testHomeIsAccessibleForAnonymousUsers(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $crawler = $client->getCrawler();
        self::assertGreaterThan(0, $crawler->filterXPath('//form[@action="/buscar"]')->count());
    }
}
