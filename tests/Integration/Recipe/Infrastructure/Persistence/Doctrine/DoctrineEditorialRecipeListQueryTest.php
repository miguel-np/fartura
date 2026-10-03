<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\ReadModel\EditorialRecipeListItem;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Infrastructure\Persistence\Doctrine\DoctrineEditorialRecipeListQuery;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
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

        $emptyItem = $this->findItemBySlugPrefix($items, 'empty-read-model');
        $draftItem = $this->findItemBySlugPrefix($items, 'draft-read-model');
        $publishedItem = $this->findItemBySlugPrefix($items, 'published-read-model');

        self::assertSame($emptyRecipeId, $emptyItem->id);
        self::assertSame('(sin título)', $emptyItem->title);
        self::assertNull($emptyItem->latest_status);
        self::assertFalse($emptyItem->published);
        self::assertFalse($emptyItem->publishable);

        self::assertSame($draftRecipeId, $draftItem->id);
        self::assertSame('Borrador actual', $draftItem->title);
        self::assertSame(RecipeStatus::Draft, $draftItem->latest_status);
        self::assertTrue($draftItem->published);
        self::assertTrue($draftItem->publishable);

        self::assertSame($publishedRecipeId, $publishedItem->id);
        self::assertSame('Título publicado', $publishedItem->title);
        self::assertSame(RecipeStatus::Published, $publishedItem->latest_status);
        self::assertTrue($publishedItem->published);
        self::assertFalse($publishedItem->publishable);
    }

    /**
     * @param list<EditorialRecipeListItem> $items
     */
    private function findItemBySlugPrefix(array $items, string $prefix): EditorialRecipeListItem
    {
        foreach ($items as $item) {
            if (str_starts_with($item->slug, $prefix . '-')) {
                return $item;
            }
        }

        self::fail('Expected read model item with slug prefix "' . $prefix . '".');
    }

    private function insertRecipe(Connection $connection, string $authorId, string $slug): string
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
