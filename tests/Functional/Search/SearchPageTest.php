<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class SearchPageTest extends FunctionalWebTestCase
{
    public function testSearchRendersHtmlResults(): void
    {
        $client = static::createClient();
        [$title] = $this->givenPublishedRecipe();

        $crawler = $client->request('GET', '/es/buscar', ['q' => $title]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Buscar recetas', $crawler->filterXPath('//h1')->text());
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
    }

    public function testExploreWithoutQueryShowsOnlyPublicRecipesAndKeepsJsonSearchContract(): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        [$visible, $slug, $visibleId] = $this->givenPublishedRecipe('Explorar visible ' . $token);
        [$hidden, , $hiddenId] = $this->givenPublishedRecipe('Explorar oculta ' . $token);
        [$withdrawn, , $withdrawnId] = $this->givenPublishedRecipe('Explorar retirada ' . $token);
        $draft = 'Explorar borrador ' . $token;
        $this->givenDraftRecipe($draft);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement("UPDATE recipe_localization SET published_at = '2100-01-01', modified_at = '2100-01-01' WHERE recipe_id = :recipe", ['recipe' => $visibleId]);
        $connection->insert('content_moderation', [
            'target_type' => 'recipe',
            'target_id' => $hiddenId,
            'visibility' => 'hidden',
            'reason' => 'other',
            'moderated_by' => null,
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $connection->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id', ['id' => $withdrawnId]);

        try {
            foreach (['/es/buscar', '/gl/procurar'] as $path) {
                $crawler = $client->request('GET', $path);
                self::assertResponseIsSuccessful();
                $section = $crawler->filter('section[aria-labelledby="explore-recipes"]');
                self::assertCount(1, $section);
                $card = $section->selectLink($visible);
                self::assertCount(1, $card);
                self::assertStringContainsString($slug, $card->link()->getUri());
                self::assertStringContainsString('from=', $card->link()->getUri());
                if (str_starts_with($path, '/gl/')) {
                    self::assertStringContainsString('content_locale=es', $card->link()->getUri());
                }
                foreach ([$hidden, $withdrawn, $draft] as $notPublic) {
                    self::assertStringNotContainsString($notPublic, (string) $client->getResponse()->getContent());
                }
                self::assertCount(0, $section->filter('[data-analytics-impression], [data-analytics-event="search_result_clicked"], [data-analytics-event="homepage_recipe_clicked"]'));
            }
            foreach (['/es/buscar', '/es/buscar/autocomplete'] as $path) {
                $client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'application/json']);
                self::assertResponseIsSuccessful();
                self::assertSame(['query' => '', 'results' => []], json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
            }
            $crawler = $client->request('GET', '/es/buscar', ['q' => 'no-matches-' . $token]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('#explore-recipes'));
            self::assertStringNotContainsString($visible, (string) $client->getResponse()->getContent());
        } finally {
            $connection->executeStatement('UPDATE recipe_localization SET published_at = CURRENT_TIMESTAMP, modified_at = CURRENT_TIMESTAMP WHERE recipe_id = :recipe', ['recipe' => $visibleId]);
        }
    }

    public function testExploreAndSearchFavoriteStateBelongsToTheCurrentUser(): void
    {
        $client = static::createClient();
        [$title, , $recipeId] = $this->givenPublishedRecipe();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'explore-owner-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $other = new UserRecord(Uuid::v7()->toRfc4122(), 'explore-other-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $entityManager->persist($owner);
        $entityManager->persist($other);
        $entityManager->flush();
        $connection = $entityManager->getConnection();
        $connection->insert('recipe_favorite', [
            'user_id' => $owner->id(),
            'recipe_id' => $recipeId,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $connection->executeStatement("UPDATE recipe_localization SET published_at = '2100-01-01', modified_at = '2100-01-01' WHERE recipe_id = :recipe", ['recipe' => $recipeId]);

        try {
            foreach ([[$owner, 'Guardado en favoritos'], [$other, 'Guardar en favoritos']] as [$user, $expected]) {
                $client->loginUser($user);
                foreach ([[], ['q' => $title]] as $parameters) {
                    $crawler = $client->request('GET', '/es/buscar', $parameters);
                    self::assertResponseIsSuccessful();
                    $card = $crawler->filter('.recipe-card[data-analytics-recipe-id="' . $recipeId . '"]');
                    self::assertCount(1, $card);
                    self::assertStringContainsString($expected, $card->filter('button')->text());
                }
            }
        } finally {
            $connection->executeStatement('UPDATE recipe_localization SET published_at = CURRENT_TIMESTAMP, modified_at = CURRENT_TIMESTAMP WHERE recipe_id = :recipe', ['recipe' => $recipeId]);
        }
    }

    public function testSearchAndAutocompleteTreatPatternCharactersLiterally(): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $title = "Salsa $token 50%_! suave";
        $this->givenPublishedRecipe($title);
        $this->givenPublishedRecipe("Salsa $token 50ab! suave");

        foreach (['/es/buscar', '/es/buscar/autocomplete'] as $path) {
            $client->request('GET', $path, ['q' => "$token 50%_!"], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([$title], array_column($payload['results'], 'title'));
        }
    }

    public function testSearchPrioritisesExactTitleMatch(): void
    {
        $client = static::createClient();
        $this->givenPublishedRecipe('Empanada de marisco');
        $this->givenPublishedRecipe('Empanada');

        $client->request('GET', '/es/buscar', ['q' => 'Empanada'], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('Empanada', $payload['results'][0]['title']);
    }

    public function testSearchExcludesUnpublishedAndHiddenRecipes(): void
    {
        $client = static::createClient();
        $token = substr(str_replace('-', '', Uuid::v7()->toRfc4122()), -8);
        $visibleTitle = 'Arroz visible ' . $token;
        $hiddenTitle = 'Arroz oculto ' . $token;
        $draftTitle = 'Arroz borrador ' . $token;
        [, , $hiddenId] = $this->givenPublishedRecipe($hiddenTitle);
        $this->givenPublishedRecipe($visibleTitle);
        $this->givenDraftRecipe($draftTitle);

        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->insert(
            'content_moderation',
            [
                'target_type' => 'recipe',
                'target_id' => $hiddenId,
                'visibility' => 'hidden',
                'reason' => 'other',
                'moderated_by' => null,
                'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        $client->request('GET', '/es/buscar', ['q' => 'Arroz'], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $titles = array_column($payload['results'], 'title');

        self::assertContains($visibleTitle, $titles);
        self::assertNotContains($hiddenTitle, $titles);
        self::assertNotContains($draftTitle, $titles);
    }

    public function testSearchAndHomepageExcludeLogicallyDeletedRecipes(): void
    {
        $client = static::createClient();
        [$title, $slug, $recipeId] = $this->givenPublishedRecipe('Receta retirada ' . bin2hex(random_bytes(4)));

        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id AND deleted_at IS NULL',
            ['id' => $recipeId],
        );

        $client->request('GET', '/es/buscar', ['q' => $title], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $search = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotContains($title, array_column($search['results'], 'title'));

        $client->request('GET', '/es');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($title, (string) $client->getResponse()->getContent());

        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/sitemap-es-1.xml');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('/es/recetas/' . $slug, (string) $client->getResponse()->getContent());
    }

    public function testAutocompleteReturnsLimitedSuggestions(): void
    {
        $client = static::createClient();
        [$title] = $this->givenPublishedRecipe();

        $client->request('GET', '/es/buscar/autocomplete', ['q' => substr($title, 0, 5)]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        /** @var array{query: string, results: list<array{slug: string, title: string, description: ?string, locale: string}>} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(substr($title, 0, 5), $payload['query']);
        self::assertNotEmpty($payload['results']);
        self::assertLessThanOrEqual(6, count($payload['results']));
        self::assertSame('es', $payload['results'][0]['locale']);
    }

    public function testSearchEntryPointsExposeAutocompleteEndpoint(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/es');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filterXPath('//form[@data-autocomplete-url]')->count());
        self::assertSame('/es/buscar/autocomplete', $crawler->filterXPath('//form[@data-autocomplete-url]')->first()->attr('data-autocomplete-url'));
    }

    public function testSearchKeepsJsonContractWhenRequested(): void
    {
        $client = static::createClient();
        [$title] = $this->givenPublishedRecipe();

        $client->request('GET', '/es/buscar', ['q' => $title], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        /** @var array{query: string, results: list<array{slug: string, title: string, description: ?string, locale: string}>} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($title, $payload['query']);
        self::assertNotEmpty($payload['results']);
        self::assertSame('es', $payload['results'][0]['locale']);
    }

    /** @return array{string, string} */
    public function testGalicianInterfaceFindsSpanishRecipeAndKeepsInterfaceLocaleInLink(): void
    {
        $client = static::createClient();
        [$title, $slug] = $this->givenPublishedRecipe();

        $crawler = $client->request('GET', '/gl/procurar', ['q' => $title]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
        self::assertSame(1, $crawler->filterXPath('//a[contains(@href, "/gl/receitas/' . $slug . '")]')->count());
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('from=', $html);
        self::assertStringContainsString('content_locale=es', $html);
        self::assertStringContainsString('Lingua: Castelán', $html);
    }

    private function givenPublishedRecipe(?string $customTitle = null): array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'search-' . substr(str_replace('-', '', $userId), -12) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $title = $customTitle ?? ('Lacon ' . substr(str_replace('-', '', $recipeId->value()), -12));
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('lacón', '300', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cocer lentamente.'));
        $recipe = Recipe::create($recipeId, Slug::fromString('search-' . substr(str_replace('-', '', $recipeId->value()), -12)), $userId, $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return [$title, $recipe->slug()->value(), $recipeId->value()];
    }
    private function givenDraftRecipe(string $title): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'search-draft-' . substr(str_replace('-', '', $userId), -12) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('arroz', '300', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cocer.'));
        $recipe = Recipe::create(
            $recipeId,
            Slug::fromString('draft-' . substr(str_replace('-', '', $recipeId->value()), -12)),
            $userId,
            $version,
        );

        static::getContainer()->get(RecipeRepository::class)->save($recipe);
    }
}
