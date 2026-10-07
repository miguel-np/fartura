<?php

declare(strict_types=1);

namespace App\Tests\Functional\Review;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Review\Application\CommunityService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class CommunityUxTest extends WebTestCase
{
    public function testNewReviewIsPublishedImmediatelyAndOnlyRecipeOwnerCanRejectIt(): void
    {
        $author = $this->createUser('author-' . bin2hex(random_bytes(4)) . '@example.test');
        $reviewer = $this->createUser('reviewer-' . bin2hex(random_bytes(4)) . '@example.test');
        $intruder = $this->createUser('intruder-' . bin2hex(random_bytes(4)) . '@example.test');

        $recipeId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(Connection::class);
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'review-owner-' . bin2hex(random_bytes(4)),
            'author_id' => $author->id(),
        ]);

        $community = static::getContainer()->get(CommunityService::class);
        $reviewId = $community->addReview($reviewer->getUserIdentifier(), $recipeId, 2, 'Demasiado salada para mi gusto.');

        $status = $connection->fetchOne('SELECT status FROM recipe_review WHERE id = :id', ['id' => $reviewId]);
        self::assertSame('published', $status);
        self::assertSame(['count' => 1, 'average' => 2.0], $community->reviewSummary($recipeId));
        self::assertCount(1, $community->approvedReviewsForRecipe($recipeId));

        try {
            $community->rejectReviewAsRecipeOwner($intruder->getUserIdentifier(), $recipeId, $reviewId);
            self::fail('A non-owner must not be able to reject reviews.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $community->rejectReviewAsRecipeOwner($author->getUserIdentifier(), $recipeId, $reviewId);
        self::assertSame(['count' => 0, 'average' => null], $community->reviewSummary($recipeId));
    }

    public function testReviewWithoutBodyIsRejected(): void
    {
        $user = $this->createUser('no-body-' . bin2hex(random_bytes(4)) . '@example.test');
        [$recipeId] = $this->givenPublishedRecipe($user->id(), 'Sin comentario');

        $community = static::getContainer()->get(CommunityService::class);

        try {
            $community->addReview($user->getUserIdentifier(), $recipeId, 3, '   ');
            self::fail('Reviews without body must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        self::assertSame(['count' => 0, 'average' => null], $community->reviewSummary($recipeId));
    }

    public function testFavoritesAndCollectionsProvideNavigablePersonalDestinations(): void
    {
        $user = $this->createUser('collections-' . bin2hex(random_bytes(4)) . '@example.test');
        [$recipeId, $slug] = $this->givenPublishedRecipe($user->id(), 'Arroz de prueba');

        $community = static::getContainer()->get(CommunityService::class);

        self::assertTrue($community->toggleFavorite($user->getUserIdentifier(), $recipeId));
        self::assertTrue($community->isFavorite($user->getUserIdentifier(), $recipeId));
        self::assertSame($slug, $community->listFavoriteRecipes($user->getUserIdentifier(), 'es')[0]['slug']);

        $collectionId = $community->createCollection($user->getUserIdentifier(), 'Para esta semana');
        $community->addRecipeToCollection($user->getUserIdentifier(), $collectionId, $recipeId);

        $collection = $community->getCollectionForUser($user->getUserIdentifier(), $collectionId, 'es');
        self::assertNotNull($collection);
        self::assertSame('Para esta semana', $collection['name']);
        self::assertCount(1, $collection['items']);
        self::assertSame('Arroz de prueba', $collection['items'][0]['title']);

        $community->removeRecipeFromCollection($user->getUserIdentifier(), $collectionId, $recipeId);
        $collection = $community->getCollectionForUser($user->getUserIdentifier(), $collectionId, 'es');
        self::assertNotNull($collection);
        self::assertCount(0, $collection['items']);
    }

    public function testProfileExposesReviewActivityRoute(): void
    {
        $client = static::createClient();
        $user = $this->createUser('profile-reviews-' . bin2hex(random_bytes(4)) . '@example.test');
        $client->loginUser($user);

        $client->request('GET', '/es/perfil/opiniones');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mis opiniones', (string) $client->getResponse()->getContent());
    }

    /** @return array{string, string} */
    private function givenPublishedRecipe(string $authorId, string $title): array
    {
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $suffix = bin2hex(random_bytes(4)) . '-' . substr(str_replace('-', '', $recipeId->value()), 0, 10);
        $slug = 'recipe-' . $suffix;

        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('harina', '500', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar y servir.'));

        $recipe = Recipe::create($recipeId, Slug::fromString($slug), $authorId, $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return [$recipeId->value(), $slug];
    }

    private function createUser(string $email): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
        static::getContainer()->get(EntityManagerInterface::class)->persist($user);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }
}
