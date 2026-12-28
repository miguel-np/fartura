<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Analytics\Application\AuthorEngagementReport;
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
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class PublicAuthorProfileTest extends FunctionalWebTestCase
{
    public function testProfileLinksFromRecipesAndListsOnlyVisiblePublishedRecipesInBothLocales(): void
    {
        $client = static::createClient();
        $authorId = $this->givenAuthor();
        [$visibleId, $visibleSpanishSlug, $visibleGalicianSlug] = $this->publishRecipe(
            $authorId,
            'Tortilla visible',
            'Tortilla visible en galego',
        );
        [$hiddenId, $hiddenSpanishSlug] = $this->publishRecipe(
            $authorId,
            'Tortilla oculta',
            'Tortilla oculta en galego',
        );

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at)
             VALUES ('recipe', :target_id, 'hidden', CURRENT_TIMESTAMP)",
            ['target_id' => $hiddenId],
        );

        $client->request('GET', '/es/recetas/' . $visibleSpanishSlug);
        self::assertResponseIsSuccessful();
        self::assertSame(
            '/es/autores/' . $authorId,
            $client->getCrawler()->filter('.recipe-author a')->attr('href'),
        );

        $client->request('GET', '/es/autores/' . $authorId);
        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Tortilla visible', $content);
        self::assertStringNotContainsString('Tortilla oculta', $content);
        self::assertStringNotContainsString('@example.test', $content);
        self::assertSame(1, $client->getCrawler()->filter('.author-profile .recipe-card')->count());
        self::assertSame(
            'http://localhost/es/autores/' . $authorId,
            $client->getCrawler()->filterXPath('//link[@rel="canonical"]')->attr('href'),
        );
        self::assertSame(
            'http://localhost/gl/autores/' . $authorId,
            $client->getCrawler()->filterXPath('//link[@hreflang="gl"]')->attr('href'),
        );
        self::assertStringContainsString('1 receta publicada', $content);
        self::assertSame(
            'author_profile_opened',
            $client->getCrawler()->filter('[data-analytics-event-on-load]')->attr('data-analytics-event-on-load'),
        );
        self::assertSame(
            'author_recipe_clicked',
            $client->getCrawler()->filter('.author-profile .recipe-card a[data-analytics-event]')->attr('data-analytics-event'),
        );

        $client->request('GET', '/gl/autores/' . $authorId);
        self::assertResponseIsSuccessful();
        $galicianHref = $client->getCrawler()->filter('.author-profile .recipe-card a')->attr('href');
        self::assertStringContainsString('/gl/receitas/' . $visibleGalicianSlug, $galicianHref);
        self::assertStringContainsString('Tortilla visible en galego', (string) $client->getResponse()->getContent());

        $client->request('GET', '/es/recetas/' . $hiddenSpanishSlug);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnonymizedAuthorCannotBeOpenedAsPublicProfile(): void
    {
        $client = static::createClient();
        $authorId = $this->givenAuthor();
        [, $spanishSlug] = $this->publishRecipe($authorId, 'Receita conservada', 'Receita conservada en galego');

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $author = $entityManager->find(UserRecord::class, $authorId);
        self::assertInstanceOf(UserRecord::class, $author);
        $author->anonymizeForDeletion();
        $entityManager->flush();

        $client->request('GET', '/es/autores/' . $authorId);
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/es/recetas/' . $spanishSlug);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Usuario eliminado', (string) $client->getResponse()->getContent());
        self::assertSame(0, $client->getCrawler()->filter('.recipe-author a')->count());
    }

    public function testAuthorEngagementExcludesRecipesWithoutCurrentPublicSlugs(): void
    {
        static::createClient();
        $authorId = $this->givenAuthor();
        [$recipeId] = $this->publishRecipe($authorId, 'Receta sin URL pública', 'Receita sen URL pública');

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :recipe_id',
            ['recipe_id' => $recipeId],
        );

        $report = static::getContainer()->get(AuthorEngagementReport::class)->forAuthor(
            $authorId,
            new DateTimeImmutable('-30 days'),
            new DateTimeImmutable(),
        );

        self::assertSame(0, $report['summary']['published_recipes']);
        self::assertSame([], $report['recipes']);
    }

    private function givenAuthor(): string
    {
        $authorId = Uuid::v7()->toRfc4122();
        $author = new UserRecord(
            $authorId,
            'author-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
        );
        $author->changePublicDisplayName('Creadora de prueba');

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($author);
        $entityManager->flush();

        return $authorId;
    }

    /** @return array{string, string, string} */
    private function publishRecipe(string $authorId, string $spanishTitle, string $galicianTitle): array
    {
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $suffix = substr(str_replace('-', '', $recipeId->value()), 0, 12);
        $spanishSlug = 'receta-es-' . $suffix;
        $galicianSlug = 'receita-gl-' . $suffix;

        $version = RecipeVersion::draft(1, $spanishTitle, 'Descripción de prueba.', 10, 20, 2, 'easy');
        $version->addIngredient(new RecipeIngredient('harina', '500', 'g', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Mezclar y cocinar.'));
        $recipe = Recipe::create(
            $recipeId,
            Slug::fromString($spanishSlug),
            $authorId,
            $version,
        );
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
            $galicianTitle,
            'Descrición de proba.',
            [['position' => 1, 'reference' => 'fariña', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Mesturar e cociñar.']],
        ));
        $recipes->publish($recipe, 1, 'gl');

        return [$recipeId->value(), $spanishSlug, $galicianSlug];
    }
}
