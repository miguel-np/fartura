<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Recipe\Application\Query\EditorialRecipeListQuery;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class EditorialRecipeListQueryTest extends WebTestCase
{
    public function testListsOnlyTheLatestVersionWithoutReconstructingTheAggregate(): void
    {
        static::createClient();

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $userId = Uuid::v7()->toRfc4122();
        $user = new UserRecord(
            $userId,
            'read-model-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        );
        $entityManager->persist($user);
        $entityManager->flush();

        $recipeId = Uuid::v7()->toRfc4122();
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'read-model-' . substr(str_replace('-', '', $recipeId), 0, 12),
            'author_id' => $userId,
        ]);

        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => 'Versión publicada',
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 2,
            'status' => 'draft',
            'title' => 'Borrador actual',
        ]);

        $items = static::getContainer()
            ->get(EditorialRecipeListQuery::class)
            ->forAuthor($userId);

        self::assertCount(1, $items);
        self::assertSame($recipeId, $items[0]->id);
        self::assertSame('Borrador actual', $items[0]->title);
        self::assertSame('draft', $items[0]->latestStatus);
        self::assertTrue($items[0]->published);
        self::assertTrue($items[0]->publishable);
    }

    public function testDoesNotReturnAnotherAuthorsRecipes(): void
    {
        static::createClient();

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $ownerId = Uuid::v7()->toRfc4122();
        $otherId = Uuid::v7()->toRfc4122();

        foreach ([$ownerId, $otherId] as $userId) {
            $user = new UserRecord(
                $userId,
                'read-model-' . bin2hex(random_bytes(4)) . '@example.test',
                'placeholder',
                ['ROLE_EDITOR'],
            );
            $entityManager->persist($user);
        }
        $entityManager->flush();

        foreach ([$ownerId, $otherId] as $authorId) {
            $recipeId = Uuid::v7()->toRfc4122();
            $connection->insert('recipe', [
                'id' => $recipeId,
                'slug' => 'read-model-' . substr(str_replace('-', '', $recipeId), 0, 12),
                'author_id' => $authorId,
            ]);
            $connection->insert('recipe_version', [
                'id' => Uuid::v7()->toRfc4122(),
                'recipe_id' => $recipeId,
                'version_number' => 1,
                'status' => 'draft',
                'title' => 'Receta ' . $authorId,
            ]);
        }

        $items = static::getContainer()
            ->get(EditorialRecipeListQuery::class)
            ->forAuthor($ownerId);

        self::assertCount(1, $items);
        self::assertSame('draft', $items[0]->latestStatus);
    }
}
