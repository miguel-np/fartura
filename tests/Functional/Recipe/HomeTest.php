<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class HomeTest extends WebTestCase
{
    public function testHomeListsPublishedRecipes(): void
    {
        $client = static::createClient();

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord(
            $userId,
            'home-' . substr(str_replace('-', '', $userId), 0, 8) . '@example.test',
            'placeholder',
        ));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $title = 'Filloas ' . substr(str_replace('-', '', $recipeId->value()), 0, 8);
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('harina', '250', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Mezclar y cocinar.'));
        $recipe = Recipe::create($recipeId, Slug::fromString('home-' . substr(str_replace('-', '', $recipeId->value()), 0, 10)), $userId, $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        $client->request('GET', '/es');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
    }

    public function testHomeExposesSharedDiscoverySearchAndPersonalRoutes(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/es');

        self::assertResponseIsSuccessful();
        self::assertSame(
            2,
            $crawler->filterXPath('//form[contains(concat(" ", normalize-space(@class), " "), " js-recipe-search ")]')->count(),
        );
        self::assertSame(1, $crawler->filterXPath('//*[@id="nav-search-q" and @role="combobox"]')->count());
        self::assertSame(1, $crawler->filterXPath('//*[@id="home-search-q" and @role="combobox"]')->count());
        self::assertSame(
            1,
            $crawler->filterXPath('//nav[contains(concat(" ", normalize-space(@class), " "), " site-nav ")]//a[@href="/es" and @aria-current="page"]')->count(),
        );
        self::assertStringContainsString('Descubrimiento de recetas', (string) $client->getResponse()->getContent());
    }

    public function testHomeRendersDistinctDiscoverySections(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'home-discovery-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
        );
        $entityManager->persist($user);
        $entityManager->flush();

        $recipes = static::getContainer()->get(RecipeRepository::class);
        $created = [];

        for ($number = 1; $number <= 10; ++$number) {
            [$recipeId, $slug] = $this->givenPublishedHomeRecipe($recipes, $user, $number);
            $created[$number] = ['id' => $recipeId, 'slug' => $slug];

            $timestamp = sprintf('2026-01-01 %02d:00:00', $number);
            $connection->update(
                'recipe_localization',
                [
                    'published_at' => $timestamp,
                    'modified_at' => $timestamp,
                ],
                ['recipe_id' => $recipeId, 'locale' => 'es'],
            );
        }

        foreach ([5, 5, 4] as $rating) {
            $connection->insert('recipe_review', [
                'id' => Uuid::v7()->toRfc4122(),
                'user_id' => $user->id(),
                'recipe_id' => $created[4]['id'],
                'rating' => $rating,
                'body' => null,
                'status' => 'approved',
                'created_at' => '2026-01-01 12:00:00',
            ]);
        }

        $crawler = $client->request('GET', '/es');

        self::assertResponseIsSuccessful();
        self::assertSame(6, $crawler->filterXPath('//*[@aria-labelledby="latest-recipes"]//*[contains(concat(" ", normalize-space(@class), " "), " recipe-card ")]')->count());
        self::assertSame(1, $crawler->filterXPath('//*[@aria-labelledby="top-rated-recipes"]//*[contains(concat(" ", normalize-space(@class), " "), " recipe-card ")]')->count());
        self::assertSame(3, $crawler->filterXPath('//*[@aria-labelledby="different-recipes"]//*[contains(concat(" ", normalize-space(@class), " "), " recipe-card ")]')->count());

        $links = $crawler->filterXPath('//*[contains(concat(" ", normalize-space(@class), " "), " recipe-card ")]//a')->each(
            static fn($node): string => (string) $node->attr('href'),
        );
        self::assertCount(count(array_unique($links)), $links);

        self::assertStringContainsString('Receta homepage 10', (string) $crawler->filterXPath('//*[@aria-labelledby="latest-recipes"]')->text());
        self::assertStringContainsString('Receta homepage 4', (string) $crawler->filterXPath('//*[@aria-labelledby="top-rated-recipes"]')->text());
        self::assertStringContainsString('4,7/5', (string) $crawler->filterXPath('//*[@aria-labelledby="top-rated-recipes"]')->text());
        self::assertStringContainsString('Receta homepage 1', (string) $crawler->filterXPath('//*[@aria-labelledby="different-recipes"]')->text());
        self::assertStringContainsString('Receta homepage 3', (string) $crawler->filterXPath('//*[@aria-labelledby="different-recipes"]')->text());
    }

    public function testHomePrioritizesRecentlyModifiedRecipes(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'home-freshness-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
        );
        $entityManager->persist($user);
        $entityManager->flush();

        $recipes = static::getContainer()->get(RecipeRepository::class);
        [$olderId, $olderSlug] = $this->givenPublishedHomeRecipe($recipes, $user, 1);
        [$modifiedId, $modifiedSlug] = $this->givenPublishedHomeRecipe($recipes, $user, 2);

        $connection->update(
            'recipe_localization',
            [
                'published_at' => '2026-01-01 10:00:00',
                'modified_at' => '2026-01-01 10:00:00',
            ],
            ['recipe_id' => $olderId, 'locale' => 'es'],
        );
        $connection->update(
            'recipe_localization',
            [
                'published_at' => '2026-01-01 09:00:00',
                'modified_at' => '2026-01-01 11:00:00',
            ],
            ['recipe_id' => $modifiedId, 'locale' => 'es'],
        );

        $crawler = $client->request('GET', '/es');

        self::assertResponseIsSuccessful();
        $latestLinks = $crawler->filterXPath('//*[@aria-labelledby="latest-recipes"]//*[contains(concat(" ", normalize-space(@class), " "), " recipe-card ")]//a')->each(
            static fn($node): string => (string) $node->attr('href'),
        );

        self::assertSame(
            [
                '/es/recetas/' . $modifiedSlug,
                '/es/recetas/' . $olderSlug,
            ],
            array_slice($latestLinks, 0, 2),
        );
    }

    public function testHomeIsAccessibleForAnonymousUsers(): void
    {
        $client = static::createClient();

        $client->request('GET', '/es');

        self::assertResponseIsSuccessful();
        $crawler = $client->getCrawler();
        self::assertGreaterThan(0, $crawler->filterXPath('//form[@action="/es/buscar"]')->count());
    }

    /**
     * @return array{string, string}
     */
    private function givenPublishedHomeRecipe(RecipeRepository $recipes, UserRecord $user, int $number): array
    {
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = 'home-discovery-' . $number . '-' . substr(str_replace('-', '', $recipeId->value()), -12);
        $version = RecipeVersion::draft(
            1,
            'Receta homepage ' . $number,
            'Descripción de la receta ' . $number . '.',
            10,
            20,
            2,
            'easy',
        );
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cocinar.'));

        $recipe = Recipe::create($recipeId, Slug::fromString($slug), $user->id(), $version);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return [$recipeId->value(), $slug];
    }
}
