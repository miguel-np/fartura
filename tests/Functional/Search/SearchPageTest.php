<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class SearchPageTest extends WebTestCase
{
    public function testSearchRendersHtmlResults(): void
    {
        $client = static::createClient();
        $title = $this->givenPublishedRecipe();

        $crawler = $client->request('GET', '/buscar', ['q' => $title]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Buscar recetas', $crawler->filterXPath('//h1')->text());
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
    }

    public function testSearchKeepsJsonContractWhenRequested(): void
    {
        $client = static::createClient();
        $title = $this->givenPublishedRecipe();

        $client->request('GET', '/buscar', ['q' => $title], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        /** @var array{query: string, results: list<array{slug: string, title: string}>} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($title, $payload['query']);
        self::assertNotEmpty($payload['results']);
    }

    private function givenPublishedRecipe(): string
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'search-' . substr(str_replace('-', '', $userId), -12) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $recipeId = Uuid::v7()->toRfc4122();
        $title = 'Lacon ' . substr(str_replace('-', '', $recipeId), -12);
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'search-' . substr(str_replace('-', '', $recipeId), -12),
            'author_id' => $userId,
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => $title,
            'description' => 'Descripcion de busqueda.',
        ]);

        return $title;
    }
}
