<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\ReadModel\EditorialRecipeListItem;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Infrastructure\Persistence\Doctrine\DoctrineEditorialRecipeListQuery;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DoctrineEditorialRecipeListQueryTest extends KernelTestCase
{
    public function testListReturnsOnlyLightweightLatestVersionData(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $authorId = Uuid::v7()->toRfc4122();
        $otherAuthorId = Uuid::v7()->toRfc4122();

        $entityManager->persist(new UserRecord(
            $authorId,
            'read-model-' . substr(str_replace('-', '', $authorId), 0, 8) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        ));
        $entityManager->persist(new UserRecord(
            $otherAuthorId,
            'read-model-other-' . substr(str_replace('-', '', $otherAuthorId), 0, 8) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        ));
        $entityManager->flush();

        $publishedRecipeId = $this->insertRecipe($connection, $authorId, 'published-read-model');
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $publishedRecipeId,
            'version_number' => 1,
            'status' => 'draft',
            'title' => 'Título antiguo',
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $publishedRecipeId,
            'version_number' => 2,
            'status' => 'published',
            'title' => 'Título publicado',
        ]);

        $draftRecipeId = $this->insertRecipe($connection, $authorId, 'draft-read-model');
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $draftRecipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => 'Versión publicada',
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $draftRecipeId,
            'version_number' => 2,
            'status' => 'draft',
            'title' => 'Borrador actual',
        ]);

        $emptyRecipeId = $this->insertRecipe($connection, $authorId, 'empty-read-model');
        $this->insertRecipe($connection, $otherAuthorId, 'other-author-read-model');

        $query = new DoctrineEditorialRecipeListQuery($connection);
        $items = $query->findByAuthor($authorId);

        self::assertCount(3, $items);
        self::assertContainsOnlyInstancesOf(EditorialRecipeListItem::class, $items);

        self::assertSame($emptyRecipeId, $items[0]->id);
        self::assertSame('(sin título)', $items[0]->title);
        self::assertNull($items[0]->latestStatus);
        self::assertFalse($items[0]->published);
        self::assertFalse($items[0]->publishable);

        self::assertSame($draftRecipeId, $items[1]->id);
        self::assertSame('Borrador actual', $items[1]->title);
        self::assertSame(RecipeStatus::Draft, $items[1]->latestStatus);
        self::assertTrue($items[1]->published);
        self::assertTrue($items[1]->publishable);

        self::assertSame($publishedRecipeId, $items[2]->id);
        self::assertSame('Título publicado', $items[2]->title);
        self::assertSame(RecipeStatus::Published, $items[2]->latestStatus);
        self::assertTrue($items[2]->published);
        self::assertFalse($items[2]->publishable);
    }

    private function insertRecipe(object $connection, string $authorId, string $slug): string
    {
        $id = Uuid::v7()->toRfc4122();

        $connection->insert('recipe', [
            'id' => $id,
            'slug' => $slug . '-' . substr(str_replace('-', '', $id), 0, 8),
            'author_id' => $authorId,
        ]);

        return $id;
    }
}
