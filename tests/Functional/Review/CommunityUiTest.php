<?php

declare(strict_types=1);

namespace App\Tests\Functional\Review;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Review\Application\CommunityService;
use App\Review\Application\ModerationService;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class CommunityUiTest extends FunctionalWebTestCase
{
    public function testReviewEditsAndDeletionRequireCsrfAndTheReviewAuthor(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->givenUser();
        $reviewer = $this->givenUser();
        [$recipeId] = $this->givenPublishedRecipe($owner);
        $reviewId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe_review', ['id' => $reviewId, 'user_id' => $reviewer->id(), 'recipe_id' => $recipeId, 'rating' => 3, 'body' => 'Original synthetic review.', 'status' => 'published', 'created_at' => '2026-01-01 00:00:00']);
        $path = '/es/recetas/' . $recipeId . '/opiniones/' . $reviewId;
        $data = ['rating' => '5', 'body' => 'Updated synthetic review.', '_return' => '/es/perfil/opiniones'];
        $client->loginUser($reviewer);
        $client->request('POST', $path . '/editar', $data);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Original synthetic review.', $connection->fetchOne('SELECT body FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
        $client->loginUser($owner);
        $client->request('POST', $path . '/editar', $data + ['_token' => $this->mutationToken($client, 'review_edit_' . $reviewId)]);
        self::assertResponseRedirects('/es/perfil/opiniones', 303);
        self::assertSame('Original synthetic review.', $connection->fetchOne('SELECT body FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
        $client->request('POST', $path . '/eliminar', ['_return' => '/es/perfil/opiniones', '_token' => $this->mutationToken($client, 'review_delete_' . $reviewId)]);
        self::assertResponseRedirects('/es/perfil/opiniones', 303);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
        $client->loginUser($reviewer);
        $client->request('POST', $path . '/editar', ['rating' => '0', 'body' => 'Invalid rating', '_return' => '/es/perfil/opiniones', '_token' => $this->mutationToken($client, 'review_edit_' . $reviewId)]);
        self::assertResponseRedirects('/es/perfil/opiniones', 303);
        self::assertSame(3, (int) $connection->fetchOne('SELECT rating FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
        $client->request('POST', $path . '/editar', $data + ['_token' => $this->mutationToken($client, 'review_edit_' . $reviewId)]);
        self::assertResponseRedirects('/es/perfil/opiniones', 303);
        self::assertSame('Updated synthetic review.', $connection->fetchOne('SELECT body FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
        self::assertSame(5, (int) $connection->fetchOne('SELECT rating FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
        $client->request('POST', $path . '/eliminar', ['_return' => '/es/perfil/opiniones', '_token' => $this->mutationToken($client, 'review_delete_' . $reviewId)]);
        self::assertResponseRedirects('/es/perfil/opiniones', 303);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
    }

    public function testCollectionItemsArePrivateAndOnlyTheOwnerCanAddOrRemoveThem(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->givenUser();
        $other = $this->givenUser();
        [$recipeId] = $this->givenPublishedRecipe($owner);
        $collectionId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe_collection', ['id' => $collectionId, 'user_id' => $owner->id(), 'name' => 'Private synthetic collection', 'created_at' => '2026-01-01 00:00:00']);
        $client->loginUser($other);
        $client->request('GET', '/es/colecciones/' . $collectionId);
        self::assertResponseStatusCodeSame(404);
        $data = ['collection_id' => $collectionId, 'recipe_id' => $recipeId, '_return' => '/es/colecciones'];
        $client->request('POST', '/es/colecciones/recetas', $data + ['_token' => $this->mutationToken($client, 'collection_item')]);
        self::assertResponseRedirects('/es/colecciones', 303);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_collection_item WHERE collection_id = :id', ['id' => $collectionId]));
        $client->loginUser($owner);
        $client->request('POST', '/es/colecciones/recetas', $data);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/es/colecciones/recetas', $data + ['_token' => $this->mutationToken($client, 'collection_item')]);
        self::assertResponseRedirects('/es/colecciones', 303);
        self::assertSame($recipeId, $connection->fetchOne('SELECT recipe_id::text FROM recipe_collection_item WHERE collection_id = :id', ['id' => $collectionId]));
        $client->loginUser($other);
        $client->request('POST', '/es/colecciones/' . $collectionId . '/recetas', $data + ['_token' => $this->mutationToken($client, 'collection_item_' . $collectionId)]);
        self::assertResponseRedirects('/es/colecciones', 303);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_collection_item WHERE collection_id = :id', ['id' => $collectionId]));
        $client->loginUser($owner);
        $client->request('POST', '/es/colecciones/' . $collectionId . '/recetas', $data + ['_token' => $this->mutationToken($client, 'collection_item_' . $collectionId)]);
        self::assertResponseRedirects('/es/colecciones', 303);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_collection_item WHERE collection_id = :id', ['id' => $collectionId]));
    }

    private function mutationToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getSession();
        $session->set('_csrf/' . $id, $token);
        $session->save();

        return $token;
    }

    public function testFavoriteReturnCannotEscapeTheApplicationOrigin(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);
        $client->loginUser($user);
        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        $form = $crawler->selectButton('☆ Guardar en favoritos')->form();
        $form['_return']->setValue('/\outside.example.test');
        $client->submit($form);
        self::assertResponseRedirects('/', 303);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(1, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $user->id(), 'recipe' => $recipeId],
        ));
    }

    public function testReviewCreationRejectsWhitespaceOnlyComment(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        $form = $crawler->selectButton('Enviar opinión')->form();
        $form['body']->setValue('   ');
        $client->submit($form);

        self::assertResponseRedirects();

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM recipe_review WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $user->id(), 'recipe' => $recipeId],
        ));
    }

    public function testUserCanToggleFavoriteAndSubmitReviewFromRecipePage(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectButton('☆ Guardar en favoritos'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-share-recipe]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-cooking-mode-open]'));

        $form = $crawler->selectButton('☆ Guardar en favoritos')->form();
        $client->submit($form);
        self::assertResponseRedirects('/es/recetas/' . $slug, 303);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $favorite = $connection->fetchOne(
            'SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $user->id(), 'recipe' => $recipeId],
        );
        self::assertSame(1, (int) $favorite);

        $client->request('GET', '/es/favoritos');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Receta comunitaria', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        $form = $crawler->selectButton('Enviar opinión')->form([
            'body' => 'Excelente receta.',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/es/recetas/' . $slug . '#community-reviews', 303);

        $review = $connection->fetchAssociative(
            'SELECT rating, status FROM recipe_review WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $user->id(), 'recipe' => $recipeId],
        );

        self::assertNotFalse($review);
        self::assertNull($review['rating']);
        self::assertSame('published', $review['status']);
    }

    public function testReviewFeedbackIsScopedToItsRecipeAndConsumedOnce(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);
        [, $otherSlug] = $this->givenPublishedRecipe($user, 'Otra receta sintética');
        $client->loginUser($user);
        $path = '/es/recetas/' . $slug;
        $crawler = $client->request('GET', $path);
        $client->submit($crawler->selectButton('Enviar opinión')->form(['body' => '   ']));
        self::assertResponseRedirects($path . '#community-reviews', 303);
        $client->followRedirect();
        self::assertSelectorExists('#community-reviews .flash-error[role="alert"]');
        self::assertSelectorNotExists('main > .flash-error');
        $client->request('GET', $path);
        self::assertSelectorNotExists('#community-reviews .flash-error');

        $crawler = $client->request('GET', $path);
        $client->submit($crawler->selectButton('Enviar opinión')->form(['body' => 'Opinión sintética publicada.']));
        self::assertResponseRedirects($path . '#community-reviews', 303);
        // If another recipe is opened instead, fall back to the global message, not that recipe's opinion section.
        $client->request('GET', '/es/recetas/' . $otherSlug);
        self::assertSelectorExists('main > .flash-success[role="status"]');
        self::assertSelectorNotExists('#community-reviews .flash-success');
        $client->request('GET', $path);
        self::assertSelectorNotExists('#community-reviews .flash-success');
        $client->request('GET', '/es/recetas/' . $recipeId . '/opiniones');
        self::assertSelectorExists('section#community-reviews');
    }

    public function testOwnReviewIsSeparatedFromPublicReviewsAndModerationStaysContextual(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);
        $otherUser = $this->givenUser();

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe_review', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $user->id(),
            'recipe_id' => $recipeId,
            'rating' => 5,
            'body' => 'Mi opinión propia.',
            'status' => 'published',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $connection->insert('recipe_review', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $otherUser->id(),
            'recipe_id' => $recipeId,
            'rating' => 4,
            'body' => 'Muy buena y fácil de seguir.',
            'status' => 'published',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $client->loginUser($user);
        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseIsSuccessful();

        $ownReview = $crawler->filterXPath('//*[@id="community-reviews"]//*[contains(concat(" ", normalize-space(@class), " "), " review-own ")]');
        $publicReview = $crawler->filterXPath('//*[@id="community-reviews"]//*[contains(concat(" ", normalize-space(@class), " "), " review-public ")]');

        self::assertCount(1, $ownReview);
        self::assertCount(1, $publicReview);
        self::assertStringContainsString('Mi opinión propia.', $ownReview->text());
        self::assertStringContainsString('Muy buena y fácil de seguir.', $publicReview->text());
        self::assertStringNotContainsString('Mi opinión propia.', $publicReview->text());
        self::assertCount(1, $crawler->filterXPath('//*[@id="community-reviews"]//details[contains(concat(" ", normalize-space(@class), " "), " review-tools ")]'));
    }

    public function testUserCanCreateCollection(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/es/colecciones');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Crear colección')->form([
            'name' => 'Cenas de diario',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/es/colecciones', 303);

        $client->followRedirect();
        self::assertStringContainsString('Cenas de diario', (string) $client->getResponse()->getContent());
    }

    public function testAnonymousUserIsRedirectedFromFavorites(): void
    {
        $client = static::createClient();

        $client->request('GET', '/es/favoritos');

        self::assertResponseRedirects('/es/acceder');
    }


    public function testPersonalSpaceSummarizesSavedRecipesAndFiltersFavorites(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        $client->submit($crawler->selectButton('☆ Guardar en favoritos')->form());

        $client->request('GET', '/es/perfil');
        self::assertResponseIsSuccessful();
        $profileHtml = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Lo que tienes guardado', $profileHtml);
        self::assertStringContainsString('Recetas guardadas para más tarde.', $profileHtml);
        self::assertStringContainsString('Gestionar seguridad', $profileHtml);
        self::assertStringContainsString('Cerrar cuenta', $profileHtml);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe_review', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $user->id(),
            'recipe_id' => $recipeId,
            'rating' => 3,
            'body' => 'Pendiente de revisión.',
            'status' => 'rejected',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $client->request('GET', '/es/perfil/opiniones');
        self::assertResponseIsSuccessful();
        $reviewHtml = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Rechazada', $reviewHtml);
        self::assertStringContainsString('profile-review-status--rejected', $reviewHtml);

        $client->request('GET', '/es/favoritos?q=Receta%20comunitaria');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Receta comunitaria', (string) $client->getResponse()->getContent());

        $client->request('GET', '/es/favoritos?q=sin-resultados');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No hay recetas guardadas que coincidan con esa búsqueda.', (string) $client->getResponse()->getContent());
    }

    public function testSoftDeletedRecipeDisappearsFromFavoritesAndPublicUrl(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/es/recetas/' . $slug);
        $client->submit($crawler->selectButton('☆ Guardar en favoritos')->form());

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe_review', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $user->id(),
            'recipe_id' => $recipeId,
            'rating' => 5,
            'body' => 'Opinión de una receta posteriormente retirada.',
            'status' => 'published',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $community = static::getContainer()->get(CommunityService::class);
        $collectionId = $community->createCollection($user->getUserId(), 'Recetas después');
        $community->addRecipeToCollection($user->getUserId(), $collectionId, $recipeId);

        $recipes = static::getContainer()->get(RecipeRepository::class);
        self::assertTrue($recipes->softDelete(RecipeId::fromString($recipeId), $user->id()));

        $client->request('GET', '/es/favoritos');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Receta comunitaria', (string) $client->getResponse()->getContent());

        $client->request('GET', '/es/perfil/opiniones');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Opinión de una receta posteriormente retirada.', (string) $client->getResponse()->getContent());

        $collection = $community->getCollectionForUser($user->getUserId(), $collectionId, 'es');
        self::assertNotNull($collection);
        self::assertSame([], $collection['items']);
        $collections = $community->listCollections($user->getUserId());
        $visibleCollection = array_values(array_filter(
            $collections,
            static fn(array $item): bool => $item['id'] === $collectionId,
        ));
        self::assertCount(1, $visibleCollection);
        self::assertSame(0, (int) $visibleCollection[0]['item_count']);

        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCollectionCountsFollowPublishedRecipeVisibilityAndPreserveItems(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        $otherUser = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($user);
        $actorId = $user->getUserId();
        $client->loginUser($user);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $community = static::getContainer()->get(CommunityService::class);
        $collectionId = $community->createCollection($actorId, 'Recetas visibles');
        $emptyId = $community->createCollection($actorId, 'Colección vacía');
        $community->addRecipeToCollection($actorId, $collectionId, $recipeId);

        $assertCounts = static function (int $expected) use ($community, $actorId, $collectionId, $emptyId): void {
            $collections = array_column($community->listCollections($actorId), null, 'id');
            self::assertArrayHasKey($collectionId, $collections);
            self::assertArrayHasKey($emptyId, $collections);
            self::assertSame($expected, $collections[$collectionId]['item_count']);
            self::assertSame(0, $collections[$emptyId]['item_count']);

            foreach (['es', 'gl'] as $locale) {
                $detail = $community->getCollectionForUser($actorId, $collectionId, $locale);
                self::assertNotNull($detail);
                self::assertCount($expected, $detail['items']);
            }
        };

        $assertCounts(1);
        $crawler = $client->request('GET', '/es/colecciones');
        self::assertResponseIsSuccessful();
        $countPath = '//li[.//a[@href="/es/colecciones/' . $collectionId . '"]]//p[@class="personal-collection-card__count"]';
        self::assertSame('1 receta', $crawler->filterXPath($countPath)->text());

        $connection->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at)
             VALUES ('recipe', :recipe, 'hidden', CURRENT_TIMESTAMP)",
            ['recipe' => $recipeId],
        );
        $assertCounts(0);
        $client->request('GET', '/es/colecciones/' . $collectionId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.page-header .page-intro', '0 recetas');
        $crawler = $client->request('GET', '/es/colecciones');
        self::assertResponseIsSuccessful();
        self::assertSame('0 recetas', $crawler->filterXPath($countPath)->text());
        $connection->executeStatement("UPDATE content_moderation SET visibility = 'visible' WHERE target_type = 'recipe' AND target_id = :recipe", ['recipe' => $recipeId]);
        $assertCounts(1);

        $connection->executeStatement('UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        $assertCounts(0);
        $connection->executeStatement('UPDATE recipe_localization SET is_published = TRUE WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        $connection->executeStatement('UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        $assertCounts(0);
        $connection->executeStatement('UPDATE recipe_localized_slug SET is_public = TRUE, is_current = FALSE WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        $assertCounts(0);
        $connection->executeStatement('UPDATE recipe_localized_slug SET is_current = TRUE WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        $connection->executeStatement("UPDATE recipe_version SET status = 'draft' WHERE recipe_id = :recipe", ['recipe' => $recipeId]);
        $assertCounts(0);
        $connection->executeStatement("UPDATE recipe_version SET status = 'published' WHERE recipe_id = :recipe", ['recipe' => $recipeId]);
        $assertCounts(1);

        $connection->executeStatement(
            "INSERT INTO recipe_localization (id, recipe_id, version_id, locale, slug, title, ingredient_text, step_text, is_published, published_at)
             SELECT :id, recipe_id, version_id, 'gl', :slug, 'Receita comunitaria', ingredient_text, step_text, TRUE, CURRENT_TIMESTAMP
             FROM recipe_localization WHERE recipe_id = :recipe AND locale = 'es'",
            ['id' => Uuid::v7()->toRfc4122(), 'slug' => $slug . '-gl', 'recipe' => $recipeId],
        );
        $connection->executeStatement(
            "INSERT INTO recipe_localized_slug (id, recipe_id, locale, slug, is_current, is_public, created_at)
             VALUES (:id, :recipe, 'gl', :slug, TRUE, TRUE, CURRENT_TIMESTAMP)",
            ['id' => Uuid::v7()->toRfc4122(), 'recipe' => $recipeId, 'slug' => $slug . '-gl'],
        );
        $assertCounts(1);
        $connection->executeStatement("UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe AND locale = 'es'", ['recipe' => $recipeId]);
        $assertCounts(1);
        $fallback = $community->getCollectionForUser($actorId, $collectionId, 'es');
        self::assertNotNull($fallback);
        self::assertSame($slug . '-gl', $fallback['items'][0]['slug']);

        $connection->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :recipe', ['recipe' => $recipeId]);
        $assertCounts(0);
        $connection->executeStatement('UPDATE recipe SET deleted_at = NULL WHERE id = :recipe', ['recipe' => $recipeId]);
        $assertCounts(1);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_collection_item WHERE collection_id = :collection AND recipe_id = :recipe', ['collection' => $collectionId, 'recipe' => $recipeId]));
        self::assertSame([], $community->listCollections($otherUser->getUserId()));
        self::assertNull($community->getCollectionForUser($otherUser->getUserId(), $collectionId, 'es'));
    }

    public function testPublicCommunityFragmentsRequireAVisiblePublishedRecipe(): void
    {
        $client = static::createClient();
        $author = $this->givenUser();
        $reviewer = $this->givenUser();
        [$recipeId] = $this->givenPublishedRecipe($author);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $community = static::getContainer()->get(CommunityService::class);
        $community->addReview($reviewer->getUserId(), $recipeId, 5, 'Opinión visible de prueba.');

        $reviews = '/es/recetas/' . $recipeId . '/opiniones';
        $favorite = '/es/recetas/' . $recipeId . '/favorito';
        $client->request('GET', $reviews);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Opinión visible de prueba.', (string) $client->getResponse()->getContent());
        $client->request('GET', $favorite);
        self::assertResponseIsSuccessful();
        self::assertSame(['count' => 1, 'average' => 5.0], $community->reviewSummary($recipeId));

        $connection->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at)
             VALUES ('recipe', :recipe, 'hidden', CURRENT_TIMESTAMP)",
            ['recipe' => $recipeId],
        );
        $client->request('GET', $reviews);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $favorite);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $community->approvedReviewsForRecipe($recipeId));
        self::assertSame(['count' => 0, 'average' => null], $community->reviewSummary($recipeId));
        self::assertSame([], $community->myReviewsForRecipe($reviewer->getUserId(), $recipeId));

        $client->loginUser($reviewer);
        $client->request('GET', '/gl/receitas/' . $recipeId . '/opinions');
        self::assertResponseStatusCodeSame(404);
        $connection->executeStatement("UPDATE content_moderation SET visibility = 'visible' WHERE target_type = 'recipe' AND target_id = :recipe", ['recipe' => $recipeId]);
        $client->request('GET', $reviews);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Opinión visible de prueba.', (string) $client->getResponse()->getContent());

        foreach ([
            ['UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe', 'UPDATE recipe_localization SET is_published = TRUE WHERE recipe_id = :recipe'],
            ['UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :recipe', 'UPDATE recipe_localized_slug SET is_public = TRUE WHERE recipe_id = :recipe'],
            ["UPDATE recipe_version SET status = 'draft' WHERE recipe_id = :recipe", "UPDATE recipe_version SET status = 'published' WHERE recipe_id = :recipe"],
            ['UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :recipe', 'UPDATE recipe SET deleted_at = NULL WHERE id = :recipe'],
        ] as [$hide, $restore]) {
            $connection->executeStatement($hide, ['recipe' => $recipeId]);
            $client->request('GET', $reviews);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $favorite);
            self::assertResponseStatusCodeSame(404);
            self::assertSame([], $community->approvedReviewsForRecipe($recipeId));
            self::assertSame(['count' => 0, 'average' => null], $community->reviewSummary($recipeId));
            $connection->executeStatement($restore, ['recipe' => $recipeId]);
            $client->request('GET', $reviews);
            self::assertResponseIsSuccessful();
        }

        foreach (['not-a-uuid', Uuid::v7()->toRfc4122()] as $unavailableId) {
            $client->request('GET', '/es/recetas/' . $unavailableId . '/opiniones');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/es/recetas/' . $unavailableId . '/favorito');
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE recipe_id = :recipe', ['recipe' => $recipeId]));
    }

    public function testPersonalRecipeLinksPreserveSelectedContentLocaleAcrossSlugCollisions(): void
    {
        $client = static::createClient();
        $user = $this->givenUser();
        [$spanishId, $sharedSlug] = $this->givenPublishedRecipe($user, 'Receta castellana única');
        [$galicianId] = $this->givenPublishedRecipe($user, 'Receta auxiliar');
        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);
        $localizations->save(new RecipeLocalization(
            RecipeId::fromString($galicianId),
            1,
            'gl',
            Slug::fromString($sharedSlug),
            'Receita galega única',
            null,
            [['position' => 1, 'reference' => 'ingrediente', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Cociñar.']],
        ));
        $localizations->publish(RecipeId::fromString($galicianId), 1, 'gl');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement("UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe AND locale = 'es'", ['recipe' => $galicianId]);

        $community = static::getContainer()->get(CommunityService::class);
        $actorId = $user->getUserId();
        $collectionId = $community->createCollection($actorId, 'Recetas en dos idiomas');
        foreach ([$spanishId, $galicianId] as $recipeId) {
            self::assertTrue($community->toggleFavorite($actorId, $recipeId));
            $community->addRecipeToCollection($actorId, $collectionId, $recipeId);
            $community->addReview($actorId, $recipeId, 5, 'Opinión de prueba.');
        }
        $client->loginUser($user);

        $scenarios = [
            ['es', 'gl', 'Receita galega única', $galicianId, ['/es/favoritos', '/es/colecciones/' . $collectionId, '/es/perfil/opiniones']],
            ['gl', 'es', 'Receta castellana única', $spanishId, ['/gl/favoritos', '/gl/coleccions/' . $collectionId, '/gl/perfil/opinions']],
        ];
        foreach ($scenarios as [$interface, $content, $title, $recipeId, $paths]) {
            foreach ($paths as $path) {
                $crawler = $client->request('GET', $path);
                self::assertResponseIsSuccessful();
                $link = $crawler->selectLink($title)->link();
                parse_str((string) parse_url($link->getUri(), PHP_URL_QUERY), $params);
                self::assertSame($content, $params['content_locale'] ?? null, $path);
                $client->click($link);
                self::assertResponseIsSuccessful();
                self::assertSelectorTextSame('h1', $title);
            }
            $favorites = $community->listFavoriteRecipes($actorId, $interface, $title);
            self::assertCount(1, $favorites);
            self::assertSame($recipeId, $favorites[0]['recipe_id']);
            self::assertSame($content, $favorites[0]['content_locale']);
        }
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_collection_item WHERE collection_id = :collection', ['collection' => $collectionId]));
    }

    public function testReportFlashMessagesUseTheModerationDomainInBothLocales(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->givenUser();
        [$recipeId] = $this->givenPublishedRecipe($owner);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        foreach ([
            ['es', 'Denuncia registrada.', 'Ya has denunciado este contenido.', 'No hemos podido registrar la denuncia.'],
            ['gl', 'Denuncia rexistrada.', 'Xa denunciaches este contido.', 'Non puidemos rexistrar a denuncia.'],
        ] as [$locale, $submitted, $duplicate, $failed]) {
            $reporter = $this->givenUser();
            $client->loginUser($reporter);
            $home = '/' . $locale;
            $client->request('GET', $home);
            $path = $home . '/denunciar/recipe/' . $recipeId;
            $token = $this->mutationToken($client, 'report_recipe_' . $recipeId);
            foreach ([['unsupported', 'error', $failed, 0], ['spam', 'success', $submitted, 1], ['spam', 'error', $duplicate, 1]] as [$reason, $type, $message, $reports]) {
                $client->request('POST', $path, ['_token' => $token, '_return' => $home, 'reason' => $reason]);
                self::assertResponseRedirects($home, 303);
                $client->followRedirect();
                self::assertSelectorTextContains('.flash-' . $type, $message);
                self::assertSame($reports, (int) $connection->fetchOne('SELECT COUNT(*) FROM content_report WHERE reporter_id = :user AND target_id = :target', ['user' => $reporter->getUserId(), 'target' => $recipeId]));
            }
        }
    }

    public function testGloballyHiddenOpinionRetainsOwnerTextButReportsEffectiveVisibility(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $author = $this->givenUser();
        $reviewer = $this->givenUser();
        $other = $this->givenUser();
        [$recipeId] = $this->givenPublishedRecipe($author);
        $community = static::getContainer()->get(CommunityService::class);
        $reviewId = $community->addReview($reviewer->getUserId(), $recipeId, 5, 'Opinión sintética para visibilidad efectiva.');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $client->loginUser($reviewer);
        $client->request('GET', '/es/recetas/' . $recipeId . '/opiniones');
        self::assertSelectorTextContains('.review-own .review-visibility', 'Visible para la comunidad');
        $moderator = $this->givenUser(['ROLE_ADMIN']);
        $moderation = static::getContainer()->get(ModerationService::class);
        $firstReport = $moderation->createReport($author->getUserId(), 'review', $reviewId, 'spam')['id'];
        $secondReport = $moderation->createReport($other->getUserId(), 'review', $reviewId, 'other')['id'];
        $moderation->resolveReport($moderator->getUserId(), $firstReport, 'resolved');
        $moderation->resolveReport($moderator->getUserId(), $secondReport, 'resolved');
        $moderation->resolveReport($moderator->getUserId(), $firstReport, 'rejected');
        // Rejecting one report must not reveal content that remains globally hidden by the other.
        $client->restart();
        $client->request('GET', '/es/recetas/' . $recipeId . '/opiniones');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.review-own');
        self::assertStringNotContainsString('Opinión sintética para visibilidad efectiva.', (string) $client->getResponse()->getContent());
        $client->loginUser($reviewer);

        foreach ([
            ['es', '/es/recetas/' . $recipeId . '/opiniones', '/es/perfil/opiniones', 'Retirada de la vista pública'],
            ['gl', '/gl/receitas/' . $recipeId . '/opinions', '/gl/perfil/opinions', 'Retirada da vista pública'],
        ] as [$locale, $fragment, $profile, $hiddenMessage]) {
            $client->request('GET', $fragment);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.review-own .review-visibility', $hiddenMessage);
            self::assertStringContainsString('Opinión sintética para visibilidad efectiva.', (string) $client->getResponse()->getContent());
            $client->request('GET', $profile);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.profile-review-card .profile-review-status', $hiddenMessage);
            self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_review WHERE id = :review', ['review' => $reviewId]));
            self::assertCount(0, $community->approvedReviewsForRecipe($recipeId));
            self::assertSame([], $community->listUserReviews($other->getUserId(), $locale));
        }

        $moderation->resolveReport($moderator->getUserId(), $secondReport, 'rejected');
        $client->request('GET', '/es/recetas/' . $recipeId . '/opiniones');
        self::assertSelectorTextContains('.review-own .review-visibility', 'Visible para la comunidad');
        $client->request('GET', '/es/perfil/opiniones');
        self::assertSelectorTextContains('.profile-review-card .profile-review-status', 'Publicada');
        self::assertCount(1, $community->approvedReviewsForRecipe($recipeId));
    }

    public function testRatingCanBeSavedAndEditedWithoutWritingAnOpinion(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser();
        $reader = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($owner);
        $client->loginUser($reader);
        $path = '/es/recetas/' . $slug;
        $ratingPath = '/es/recetas/' . $recipeId . '/valoracion';
        $client->request('POST', $ratingPath, ['rating' => '4', '_return' => $path]);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $path);
        $crawler = $client->getCrawler();
        $client->submit($crawler->selectButton('Guardar valoración')->form(['rating' => '4']));
        self::assertResponseRedirects($path . '#community-reviews', 303);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.reviews-summary__score', '4,0/5');
        $client->submit($crawler->selectButton('Guardar valoración')->form(['rating' => '2']));
        self::assertResponseRedirects($path . '#community-reviews', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('.reviews-summary__score', '2,0/5');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe', ['user' => $reader->id(), 'recipe' => $recipeId]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE user_id = :user AND recipe_id = :recipe', ['user' => $reader->id(), 'recipe' => $recipeId]));
    }

    public function testPublisherCanCloseAndReopenOpinionsWithoutHidingScoresOrLosingComments(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->givenUser(['ROLE_EDITOR']);
        $this->designatePublisher($owner);
        $reader = $this->givenUser();
        $other = $this->givenUser(['ROLE_EDITOR']);
        [$recipeId, $slug] = $this->givenPublishedRecipe($owner);
        $community = static::getContainer()->get(CommunityService::class);
        $existing = $community->addReview($reader->id(), $recipeId, 5, 'Una opinión que debe conservarse.');
        $rejected = $community->addReview($other->id(), $recipeId, null, 'Comentario moderado anteriormente.');
        $community->rejectReviewAsRecipeOwner($owner->id(), $recipeId, $rejected);
        [$foreignId] = $this->givenPublishedRecipe($other);
        $path = '/es/recetas/' . $slug;
        $settings = '/es/editor/recetas/' . $recipeId . '/opiniones';
        $client->loginUser($other);
        $client->request('POST', $settings, ['enabled' => '0']);
        self::assertResponseStatusCodeSame(403);
        $client->loginUser($owner);
        $client->request('POST', '/es/editor/recetas/' . $foreignId . '/opiniones', ['enabled' => '0', '_token' => $this->mutationToken($client, 'recipe_opinions_' . $foreignId)]);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $settings, ['enabled' => '0']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $settings, ['enabled' => '0', '_token' => $this->mutationToken($client, 'recipe_opinions_' . $recipeId)]);
        self::assertResponseRedirects($settings, 303);
        $client->loginUser($reader);
        $crawler = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Una opinión que debe conservarse.', (string) $client->getResponse()->getContent());
        self::assertSelectorNotExists('textarea[name="body"]');
        self::assertSelectorTextContains('.reviews-summary__score', '5,0/5');
        $client->submit($crawler->selectButton('Guardar valoración')->form(['rating' => '3']));
        self::assertResponseRedirects($path . '#community-reviews', 303);
        $client->request('POST', '/es/recetas/' . $recipeId . '/opiniones', ['rating' => '1', 'body' => 'Intento directo', '_return' => $path . '#community-reviews', '_token' => $this->mutationToken($client, 'review_' . $recipeId)]);
        self::assertResponseRedirects($path . '#community-reviews', 303);
        $client->followRedirect();
        self::assertSelectorExists('#community-reviews .flash-error');
        self::assertSelectorTextContains('.reviews-summary__score', '3,0/5');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE recipe_id = :recipe', ['recipe' => $recipeId]));
        self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_review WHERE id = :id', ['id' => $existing]));
        $client->request('GET', '/es/recetas/' . $recipeId . '/opiniones');
        self::assertStringNotContainsString('Una opinión que debe conservarse.', (string) $client->getResponse()->getContent());
        $client->loginUser($owner);
        $client->request('POST', $settings, ['enabled' => '1', '_token' => $this->mutationToken($client, 'recipe_opinions_' . $recipeId)]);
        self::assertResponseRedirects($settings, 303);
        $client->request('GET', $path);
        self::assertStringContainsString('Una opinión que debe conservarse.', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Comentario moderado anteriormente.', (string) $client->getResponse()->getContent());
        self::assertSame('rejected', $connection->fetchOne('SELECT status FROM recipe_review WHERE id = :id', ['id' => $rejected]));
        self::assertSelectorTextContains('.reviews-summary__score', '3,0/5');
    }

    public function testClosedOpinionsCanBeDeletedPrivatelyByTheirWriterWithoutChangingRating(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser();
        $reader = $this->givenUser();
        [$recipeId] = $this->givenPublishedRecipe($owner);
        $community = static::getContainer()->get(CommunityService::class);
        $opinion = $community->addReview($reader->id(), $recipeId, 5, 'Comentario propio oculto.');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE recipe SET comments_enabled = FALSE WHERE id = :id', ['id' => $recipeId]);
        $client->loginUser($reader);
        $crawler = $client->request('GET', '/es/perfil/opiniones');
        self::assertSelectorTextContains('.profile-review-card', 'Comentario propio oculto.');
        $client->submit($crawler->selectButton('Eliminar opinión')->form());
        self::assertResponseRedirects('/es/perfil/opiniones', 303);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE id = :id', ['id' => $opinion]));
        self::assertSame(5, (int) $connection->fetchOne('SELECT rating FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe', ['user' => $reader->id(), 'recipe' => $recipeId]));
    }

    public function testLegacyRatingOnlyRowsDoNotRenderAnEmptyComment(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser();
        $reader = $this->givenUser();
        [$recipeId, $slug] = $this->givenPublishedRecipe($owner);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe_review', ['id' => Uuid::v7()->toRfc4122(), 'recipe_id' => $recipeId, 'user_id' => $reader->id(), 'rating' => 4, 'body' => null, 'status' => 'approved', 'created_at' => '2026-01-01 00:00:00']);
        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.review-public');
        $client->loginUser($reader);
        $client->request('GET', '/es/perfil/opiniones');
        self::assertSelectorNotExists('.profile-review-card');
    }

    public function testSearchUsesIndependentRatingInsteadOfWrittenComment(): void
    {
        static::createClient();
        $owner = $this->givenUser();
        $reader = $this->givenUser();
        $title = 'Voto de búsqueda ' . bin2hex(random_bytes(5));
        [$first] = $this->givenPublishedRecipe($owner, $title);
        [$second] = $this->givenPublishedRecipe($owner, $title);
        $ratings = static::getContainer()->get(\App\Review\Application\RecipeRatingService::class);
        $search = static::getContainer()->get(\App\Search\Application\Port\SearchEngine::class);
        $ratings->save($reader->id(), $first, 1);
        $ratings->save($reader->id(), $second, 5);
        self::assertSame($second, $search->search($title, 'es')[0]['recipe_id']);
        $ratings->save($reader->id(), $second, 1);
        $ratings->save($reader->id(), $first, 5);
        self::assertSame($first, $search->search($title, 'es')[0]['recipe_id']);
    }

    /** @param list<string> $roles */
    private function givenUser(array $roles = []): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'community-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            $roles,
        );
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /** @return array{string, string} */
    private function givenPublishedRecipe(UserRecord $user, string $title = 'Receta comunitaria'): array
    {
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = 'community-' . str_replace('-', '', $recipeId->value());
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cocinar.'));
        $recipe = Recipe::create($recipeId, Slug::fromString($slug), $user->id(), $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return [$recipeId->value(), $slug];
    }
}
