<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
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

        $version = RecipeVersion::draft(1, 'Synthetic public recipe');
        $version->addIngredient(new RecipeIngredient('potato', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cook.'));
        $recipe = Recipe::create(RecipeId::fromString($recipeId), Slug::fromString('favorite-' . substr(str_replace('-', '', $recipeId), 0, 10)), $userId, $version);
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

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
