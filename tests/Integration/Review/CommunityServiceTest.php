<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review;

use App\Review\Application\CommunityService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class CommunityServiceTest extends KernelTestCase
{
    public function testFavoriteToggleUsesDatabaseConflictHandling(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $userId = Uuid::v7()->toRfc4122();
        $email = 'favorite-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test';
        $recipeId = Uuid::v7()->toRfc4122();

        $entityManager->persist(new UserRecord($userId, $email, 'placeholder'));
        $entityManager->flush();

        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'favorite-' . substr(str_replace('-', '', $recipeId), 0, 10),
            'author_id' => $userId,
        ]);

        $community = self::getContainer()->get(CommunityService::class);

        self::assertTrue($community->toggleFavorite($userId, $recipeId));
        self::assertFalse($community->toggleFavorite($userId, $recipeId));
        self::assertSame(
            0,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
                ['user' => $userId, 'recipe' => $recipeId],
            ),
        );
    }
}
