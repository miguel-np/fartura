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
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class PublicRecipeSeoTest extends FunctionalWebTestCase
{
    public function testLocalizedPagesExposeCanonicalAlternatesAndRecipeMetadata(): void
    {
        $client = static::createClient();
        [$recipeId, $spanishSlug, $galicianSlug] = $this->givenPublishedRecipe();
        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);

        $client->request('GET', '/es/recetas/' . $spanishSlug);

        self::assertResponseIsSuccessful();
        self::assertSame(
            "default-src 'self'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'",
            $client->getResponse()->headers->get('Content-Security-Policy'),
        );
        self::assertStringNotContainsString('<style', strtolower((string) $client->getResponse()->getContent()));
        $crawler = $client->getCrawler();
        self::assertSame('http://localhost/es/recetas/' . $spanishSlug, $crawler->filterXPath('//link[@rel="canonical"]')->attr('href'));
        self::assertSame('http://localhost/es/recetas/' . $spanishSlug, $crawler->filterXPath('//meta[@property="og:url"]')->attr('content'));
        self::assertSame('http://localhost/es/recetas/' . $spanishSlug, $crawler->filterXPath('//link[@hreflang="es"]')->attr('href'));
        self::assertSame('http://localhost/gl/receitas/' . $galicianSlug, $crawler->filterXPath('//link[@hreflang="gl"]')->attr('href'));

        /** @var array<string, mixed> $jsonLd */
        $jsonLd = json_decode($crawler->filterXPath('//script[@type="application/ld+json"]')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Recipe', $jsonLd['@type']);
        self::assertSame('http://localhost/es/recetas/' . $spanishSlug, $jsonLd['url']);
        self::assertSame(['@type' => 'Person', 'name' => 'Cocinera de prueba'], $jsonLd['author']);
        self::assertArrayHasKey('datePublished', $jsonLd);
        self::assertArrayHasKey('dateModified', $jsonLd);

        $client->request('GET', '/gl/receitas/' . $galicianSlug);
        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost/gl/receitas/' . $galicianSlug, $client->getCrawler()->filterXPath('//link[@rel="canonical"]')->attr('href'));

        $client->request('GET', '/gl/receitas/' . $spanishSlug);
        self::assertResponseIsSuccessful();
        self::assertSame('gl', $client->getCrawler()->filterXPath('//html')->attr('lang'));
        self::assertSame('http://localhost/es/recetas/' . $spanishSlug, $client->getCrawler()->filterXPath('//link[@rel="canonical"]')->attr('href'));
        self::assertStringContainsString('Empanada es', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Receita · Castelán', (string) $client->getResponse()->getContent());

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

        $client->request('GET', '/sitemap-es-999.xml');
        self::assertResponseStatusCodeSame(404);

        $this->publishNewSpanishSlug($recipeId, $localizations);
        $client->request('GET', '/es/recetas/' . $spanishSlug);
        self::assertResponseRedirects('/es/recetas/empanada-nueva', 301);
    }


    public function testRobotsAndSitemapsRespectGlobalRecipeVisibility(): void
    {
        $client = static::createClient();
        [$hiddenRecipeId, $hiddenSpanishSlug, $hiddenGalicianSlug] = $this->givenPublishedRecipe();
        [, $visibleSpanishSlug] = $this->givenPublishedRecipe();

        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);
        $spanishCountBeforeModeration = $localizations->countPublished('es');
        $galicianCountBeforeModeration = $localizations->countPublished('gl');

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at)
             VALUES ('recipe', :target_id, 'hidden', CURRENT_TIMESTAMP)",
            ['target_id' => $hiddenRecipeId],
        );

        self::assertSame($spanishCountBeforeModeration - 1, $localizations->countPublished('es'));
        self::assertSame($galicianCountBeforeModeration - 1, $localizations->countPublished('gl'));

        $client->request('GET', '/robots.txt');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Sitemap: http://localhost/sitemap.xml', (string) $client->getResponse()->getContent());

        $client->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        $indexXml = new \DOMDocument();
        self::assertTrue($indexXml->loadXML((string) $client->getResponse()->getContent(), LIBXML_NONET));

        $client->request('GET', '/sitemap-es-1.xml');
        self::assertResponseIsSuccessful();
        $sitemap = (string) $client->getResponse()->getContent();
        self::assertStringContainsString($visibleSpanishSlug, $sitemap);
        self::assertStringNotContainsString($hiddenSpanishSlug, $sitemap);
        self::assertStringNotContainsString('xmlns:xhtml', $sitemap);

        $sitemapXml = new \DOMDocument();
        self::assertTrue($sitemapXml->loadXML($sitemap, LIBXML_NONET));

        $client->request('GET', '/sitemap-gl-1.xml');
        self::assertResponseIsSuccessful();
        $galicianSitemap = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString($hiddenGalicianSlug, $galicianSitemap);
        $galicianSitemapXml = new \DOMDocument();
        self::assertTrue($galicianSitemapXml->loadXML($galicianSitemap, LIBXML_NONET));

        $client->request('GET', '/es/recetas/' . $hiddenSpanishSlug);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRecipeExperienceExposesCookingModeProgressAndScalableServings(): void
    {
        $client = static::createClient();
        [, $spanishSlug] = $this->givenPublishedRecipe();

        $client->request('GET', '/es/recetas/' . $spanishSlug);

        self::assertResponseIsSuccessful();
        $crawler = $client->getCrawler();

        self::assertCount(1, $crawler->filterXPath('//*[@data-cooking-mode-open]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-share-recipe]'));
        self::assertCount(1, $crawler->filterXPath('//header[contains(concat(" ", normalize-space(@class), " "), " recipe-header--text-only ")]'));
        self::assertSame('2', $crawler->filterXPath('//*[@data-servings-output]')->text());
        self::assertSame('1', $crawler->filterXPath('//*[@data-recipe-step="1"]')->attr('data-recipe-step'));
        self::assertSame('500', $crawler->filterXPath('//*[@data-ingredient-quantity]')->attr('data-ingredient-quantity'));
        self::assertStringContainsString('1 de 1', $crawler->filterXPath('//*[@data-cooking-progress]')->text());
        self::assertSame('Siguiente paso', $crawler->filterXPath('//*[@data-cooking-next]')->attr('data-next-label'));
        self::assertStringContainsString('Empezar modo cocina', (string) $client->getResponse()->getContent());
    }

    /** @return array{string, string, string} */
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
        $suffix = substr(str_replace('-', '', $recipeId->value()), 0, 12);
        $spanishSlug = 'empanada-es-' . $suffix;
        $galicianSlug = 'empanada-gl-' . $suffix;
        $recipe = Recipe::create($recipeId, Slug::fromString($spanishSlug), $authorId, $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);
        $localizations->save(new RecipeLocalization(
            $recipeId,
            1,
            'gl',
            Slug::fromString($galicianSlug),
            'Empanada gl',
            'Receita galega.',
            [['position' => 1, 'reference' => 'fariña', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Amasar e cocer.']],
        ));
        $recipes->publish($recipe, 1, 'gl');

        return [$recipeId->value(), $spanishSlug, $galicianSlug];
    }

    private function publishNewSpanishSlug(string $recipeId, RecipeLocalizationRepository $localizations): void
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
        $version = RecipeVersion::draft($number, $title, 'Descripción de prueba.', 10, 20, 2, 'easy');
        $version->addIngredient(new RecipeIngredient('harina', '500', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Amasar y hornear.'));

        return $version;
    }
}
