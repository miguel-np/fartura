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
use App\Shared\Application\PersonalSpaceService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class CommunityIdentityTest extends KernelTestCase
{
    public function testAuthenticatedActorRemainsBoundToItsOriginalAccountDuringEmailReassignment(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $original = new UserRecord(Uuid::v7()->toRfc4122(), 'stable-identity-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $other = new UserRecord(Uuid::v7()->toRfc4122(), 'other-identity-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($original);
        $manager->persist($other);
        $manager->flush();
        $capturedEmail = $original->getUserIdentifier();
        $recipeId = Uuid::v7()->toRfc4122();
        $version = RecipeVersion::draft(1, 'Synthetic public recipe');
        $version->addIngredient(new RecipeIngredient('potato', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cook.'));
        $recipe = Recipe::create(RecipeId::fromString($recipeId), Slug::fromString('identity-' . $recipeId), $original->id(), $version);
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $connection->insert('recipe_collection', ['id' => Uuid::v7()->toRfc4122(), 'user_id' => $other->id(), 'name' => 'Synthetic private collection', 'created_at' => '2026-01-01 00:00:00']);
        $writer = DriverManager::getConnection($connection->getParams());
        try {
            // The request already authenticated as the original account before the reassignment.
            $writer->transactional(function () use ($writer, $original, $other, $capturedEmail): void {
                $writer->update('app_user', ['email' => 'new-' . $capturedEmail], ['id' => $original->id()]);
                $writer->update('app_user', ['email' => $capturedEmail], ['id' => $other->id()]);
            });
            $community = self::getContainer()->get(CommunityService::class);
            // The authenticated request keeps the original stable account ID, not its captured login email.
            $community->toggleFavorite($original->getUserId(), $recipeId);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :id AND recipe_id = :recipe', ['id' => $original->id(), 'recipe' => $recipeId]));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :id AND recipe_id = :recipe', ['id' => $other->id(), 'recipe' => $recipeId]));
            $personal = self::getContainer()->get(PersonalSpaceService::class);
            self::assertSame(0, $personal->summary($original->getUserId())['collections']);
            self::assertSame(1, $personal->summary($other->getUserId())['collections']);
            self::assertSame([$recipeId], $personal->favoriteRecipeIds($original->getUserId(), [$recipeId]));
            self::assertSame([], $personal->favoriteRecipeIds($other->getUserId(), [$recipeId]));

            // Mutable identifiers cannot be used to address another account.
            try {
                $community->toggleFavorite($capturedEmail, $recipeId);
                self::fail('A captured login email must not be accepted as an actor ID.');
            } catch (RuntimeException $exception) {
                self::assertSame('Authenticated account identifier is invalid.', $exception->getMessage());
            }
            $writer->update('app_user', ['is_active' => false], ['id' => $original->id()], ['is_active' => Types::BOOLEAN]);
            try {
                $personal->summary($original->getUserId());
                self::fail('An inactive account must not be accepted.');
            } catch (RuntimeException $exception) {
                self::assertSame('Authenticated active account was not found.', $exception->getMessage());
            }
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_favorite WHERE recipe_id = :recipe', ['recipe' => $recipeId]));
        } finally {
            $writer->close();
            $connection->delete('recipe', ['id' => $recipeId]);
            $connection->delete('app_user', ['id' => $original->id()]);
            $connection->delete('app_user', ['id' => $other->id()]);
        }
    }
}
