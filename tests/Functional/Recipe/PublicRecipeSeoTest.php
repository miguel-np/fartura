<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class PublicRecipeSeoTest extends WebTestCase
{
    public function testLocalizedPagesExposeCanonicalAlternatesAndRecipeMetadata(): void
    {
        $client = static::createClient();
        [$recipeId, $authorId] = $this->givenPublishedRecipe();
        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);

        $client->request('GET', '/es/recetas/empanada-es');

        self::assertResponseIsSuccessful();
        $crawler = $client->getCrawler();
        self::assertSame('http://localhost/es/recetas/empanada-es', $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame('http://localhost/es/recetas/empanada-es', $crawler->filter('meta[property="og:url"]')->attr('content'));
        self::assertSame('http://localhost/es/recetas/empanada-es', $crawler->filter('link[hreflang="es"]')->attr('href'));
        self::assertSame('http://localhost/gl/receitas/empanada-gl', $crawler->filter('link[hreflang="gl"]')->attr('href'));

        /** @var array<string, mixed> $jsonLd */
        $jsonLd = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Recipe', $jsonLd['@type']);
        self::assertSame('http://localhost/es/recetas/empanada-es', $jsonLd['url']);
        self::assertSame(['@type' => 'Person', 'name' => 'Cocinera de prueba'], $jsonLd['author']);
        self::assertArrayHasKey('datePublished', $jsonLd);
        self::assertArrayHasKey('dateModified', $jsonLd);

        $client->request('GET', '/gl/receitas/empanada-gl');
        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost/gl/receitas/empanada-gl', $client->getCrawler()->filter('link[rel="canonical"]')->attr('href'));

        $client->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/sitemap-es-1.xml', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('/sitemap-gl-1.xml', (string) $client->getResponse()->getContent());

        foreach (['sitemap-es-1.xml', 'sitemap-gl-1.xml'] as $sitemap) {
            $client->request('GET', '/' . $sitemap);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('http://localhost/', (string) $client->getResponse()->getContent());
            self::assertStringContainsString('lastmod', (string) $client->getResponse()->getContent());
        }

        $this->publishNewSpanishSlug($recipeId, $authorId, $localizations);
        $client->request('GET', '/es/recetas/empanada-es');
        self::assertResponseRedirects('/es/recetas/empanada-nueva', 301);
    }

    /** @return array{string, string} */
    private function givenPublishedRecipe(): array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $authorId = Uuid::v7()->toRfc4122();
        $author = new UserRecord($authorId, 'seo-' . bin2hex(random_bytes(4)) . '@example.test', 'placeholder');
        $author->changePublicDisplayName('Cocinera de prueba');
        $entityManager->persist($author);
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = $this->version(1, 'Empanada es');
        $recipe = Recipe::create($recipeId, Slug::fromString('empanada-es'), $authorId, $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);
        $localizations->save(new RecipeLocalization(
            $recipeId,
            1,
            'gl',
            Slug::fromString('empanada-gl'),
            'Empanada gl',
            'Receita galega.',
            [['position' => 1, 'reference' => 'fariña', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Amasar e cocer.']],
        ));
        $recipes->publish($recipe, 1, 'gl');

        return [$recipeId->value(), $authorId];
    }

    private function publishNewSpanishSlug(string $recipeId, string $authorId, RecipeLocalizationRepository $localizations): void
    {
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipe = $recipes->get(RecipeId::fromString($recipeId));
        self::assertNotNull($recipe);
        $recipe->addVersion($this->version(2, 'Empanada nova'));
        $recipes->save($recipe);
        $localizations->save(new RecipeLocalization(
            RecipeId::fromString($recipeId),
            2,
            'es',
            Slug::fromString('empanada-nueva'),
            'Empanada nova',
            'Receita actualizada.',
            [['position' => 1, 'reference' => 'harina', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Amasar e cocer.']],
        ));
        $recipe->publishVersion(2);
        $recipes->publish($recipe, 2, 'es');
    }

    private function version(int $number, string $title): RecipeVersion
    {
        $version = RecipeVersion::draft($number, $title);
        $version->addIngredient(new RecipeIngredient('harina', '500', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Amasar y hornear.'));

        return $version;
    }
}
