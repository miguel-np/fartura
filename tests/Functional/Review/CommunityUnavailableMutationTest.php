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
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class CommunityUnavailableMutationTest extends FunctionalWebTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function unavailableMutations(): iterable
    {
        foreach (['hidden', 'unpublished', 'unknown'] as $state) {
            foreach (['favorite', 'review', 'collection', 'api-favorite', 'api-review'] as $action) {
                yield $state . ' ' . $action => [$state, $action];
            }
        }
    }

    #[DataProvider('unavailableMutations')]
    public function testNewInteractionsCannotBeCreatedOnUnavailableRecipes(string $state, string $action): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->user();
        $actor = $this->user();
        $recipeId = 'unknown' === $state ? Uuid::v7()->toRfc4122() : $this->publishedRecipe($owner);
        $community = static::getContainer()->get(CommunityService::class);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $collectionId = $community->createCollection($actor->id(), 'Colección sintética');
        $client->loginUser($actor);
        $client->request('GET', '/es');

        // Tokens correspond to the same usable form before the recipe is withdrawn.
        $tokenId = match ($action) {
            'favorite' => 'favorite_' . $recipeId,
            'review' => 'review_' . $recipeId,
            'collection' => 'collection_item',
            'api-favorite' => 'community_favorite',
            'api-review' => 'community_review',
            default => throw new \LogicException('Unexpected action'),
        };
        $token = $this->mutationToken($client, $tokenId);
        if ('hidden' === $state) {
            $connection->executeStatement(
                "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :recipe, 'hidden', CURRENT_TIMESTAMP)",
                ['recipe' => $recipeId],
            );
        } elseif ('unpublished' === $state) {
            $connection->executeStatement('UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        }

        if (str_starts_with($action, 'api-')) {
            $path = ('api-favorite' === $action ? '/api/community/favorites/' : '/api/community/reviews/') . $recipeId;
            $client->request('POST', $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: json_encode('api-review' === $action ? ['rating' => 4, 'body' => 'Opinión sintética'] : [], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(404);
        } else {
            [$path, $data] = match ($action) {
                'favorite' => ['/es/recetas/' . $recipeId . '/favorito', []],
                'review' => ['/es/recetas/' . $recipeId . '/opiniones', ['rating' => '4', 'body' => 'Opinión sintética']],
                'collection' => ['/es/colecciones/recetas', ['collection_id' => $collectionId, 'recipe_id' => $recipeId]],
                default => throw new \LogicException('Unexpected action'),
            };
            $client->request('POST', $path, $data + ['_token' => $token, '_return' => '/es']);
            $responseStatus = $client->getResponse()->getStatusCode();
            self::assertContains($responseStatus, [303, 404], 'Unavailable content must return a recoverable error, not a server error.');
            if (303 === $responseStatus) {
                $client->followRedirect();
                self::assertSelectorExists('.flash-error[role="alert"]');
            }
        }

        $params = ['recipe' => $recipeId, 'actor' => $actor->id()];
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_favorite WHERE recipe_id = :recipe AND user_id = :actor', $params));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE recipe_id = :recipe AND user_id = :actor', $params));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_collection_item WHERE recipe_id = :recipe AND collection_id = :collection', ['recipe' => $recipeId, 'collection' => $collectionId]));
    }

    public function testAnExistingFavoriteCanBeRemovedAfterTheRecipeIsHidden(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->user();
        $actor = $this->user();
        $recipeId = $this->publishedRecipe($owner);
        $community = static::getContainer()->get(CommunityService::class);
        self::assertTrue($community->toggleFavorite($actor->id(), $recipeId));
        $client->loginUser($actor);
        $client->request('GET', '/es');
        $token = $this->mutationToken($client, 'favorite_' . $recipeId);
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :recipe, 'hidden', CURRENT_TIMESTAMP)",
            ['recipe' => $recipeId],
        );

        $client->request('POST', '/es/recetas/' . $recipeId . '/favorito', ['_token' => $token, '_return' => '/es/favoritos']);
        self::assertResponseRedirects('/es/favoritos', 303);
        self::assertFalse($community->isFavorite($actor->id(), $recipeId));
    }

    public function testReviewApiStatusMatchesImmediatelyPublicReview(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->user();
        $reader = $this->user();
        $recipeId = $this->publishedRecipe($owner);
        $client->loginUser($reader);
        $client->request('GET', '/es');
        $token = $this->mutationToken($client, 'community_review');
        $body = 'Opinión sintética visible inmediatamente.';
        $client->request('POST', '/api/community/reviews/' . $recipeId, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: json_encode(['rating' => 4, 'body' => $body], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsString($payload['id']);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $published = $connection->fetchOne('SELECT status FROM recipe_review WHERE id = :id', ['id' => $payload['id']]);
        self::assertSame('published', $published);
        $client->restart();
        $client->request('GET', '/es/recetas/' . $recipeId . '/opiniones');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#community-reviews', $body);
        // v1 clients still receive the original field; new clients use publication_status.
        self::assertSame('pending', $payload['status']);
        self::assertSame($published, $payload['publication_status'] ?? null);
    }

    public function testApiAllowsIndependentRatingsButBlocksCommentsWhenClosed(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->user();
        $reader = $this->user();
        $recipeId = $this->publishedRecipe($owner);
        $client->loginUser($reader);
        $client->request('GET', '/es');
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->mutationToken($client, 'community_rating')];
        $client->request('PUT', '/api/community/ratings/' . $recipeId, server: $headers, content: '{"rating":5}');
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE recipe SET comments_enabled = FALSE WHERE id = :id', ['id' => $recipeId]);
        $client->request('PUT', '/api/community/ratings/' . $recipeId, server: $headers, content: '{"rating":2}');
        self::assertResponseIsSuccessful();
        $client->request('PUT', '/api/community/ratings/' . $recipeId, server: $headers, content: '{"rating":6}');
        self::assertResponseStatusCodeSame(422);
        $reviewHeaders = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->mutationToken($client, 'community_review')];
        $client->request('POST', '/api/community/reviews/' . $recipeId, server: $reviewHeaders, content: '{"rating":1,"body":"No publicar"}');
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('opinions_closed', (string) $client->getResponse()->getContent());
        self::assertSame(2, (int) $connection->fetchOne('SELECT rating FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe', ['user' => $reader->id(), 'recipe' => $recipeId]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE recipe_id = :recipe', ['recipe' => $recipeId]));
        $connection->executeStatement('UPDATE recipe SET comments_enabled = TRUE WHERE id = :id', ['id' => $recipeId]);
        $client->request('POST', '/api/community/reviews/' . $recipeId, server: $reviewHeaders, content: '{"body":"Solo texto"}');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, (int) $connection->fetchOne('SELECT rating FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe', ['user' => $reader->id(), 'recipe' => $recipeId]));
    }

    private function user(): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'stale-recipe-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function publishedRecipe(UserRecord $owner): string
    {
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Receta sintética no disponible');
        $version->addIngredient(new RecipeIngredient('patata', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cocinar.'));
        $recipe = Recipe::create($id, Slug::fromString('stale-recipe-' . str_replace('-', '', $id->value())), $owner->id(), $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return $id->value();
    }

    private function mutationToken(KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getSession();
        $session->set('_csrf/' . $id, $token);
        $session->save();

        return $token;
    }
}
