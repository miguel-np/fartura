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
use App\Tests\Support\LegacyRecipeAssociationFixture;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class PublicRecipeLocalizationIntegrityTest extends FunctionalWebTestCase
{
    public function testThePublicPageAndSitemapRejectLocalizationFromAnotherRecipeVersion(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = $this->user();
        $recipe = $this->publish($owner, 'Receta original');
        $other = $this->publish($owner, 'Receta distinta');
        $slug = 'traduccion-' . str_replace('-', '', $recipe->id()->value());
        $this->publishTranslation($recipe, $slug);
        $client->request('GET', '/gl/receitas/' . $slug);
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        LegacyRecipeAssociationFixture::withLegacyLocalizationRelation($connection, function () use ($connection, $other, $recipe, $client, $slug): void {
            $connection->executeStatement(
                "UPDATE recipe_localization SET version_id = (SELECT id FROM recipe_version WHERE recipe_id = :other AND status = 'published') WHERE recipe_id = :id AND locale = 'gl'",
                ['id' => $recipe->id()->value(), 'other' => $other->id()->value()],
            );

            $client->request('GET', '/gl/receitas/' . $slug);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/sitemap-gl-1.xml');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString($slug, (string) $client->getResponse()->getContent());
            self::assertSame($connection, static::getContainer()->get(EntityManagerInterface::class)->getConnection());
            self::assertTrue($connection->isTransactionActive());
        });
        $client->request('GET', '/gl/receitas/' . $slug);
        self::assertResponseIsSuccessful();
    }

    public function testAlternatesOnlyAdvertiseCurrentPublicTranslations(): void
    {
        $client = static::createClient();
        $recipe = $this->publish($this->user(), 'Receta con traducción');
        $slug = 'traduccion-' . str_replace('-', '', $recipe->id()->value());
        $this->publishTranslation($recipe, $slug);
        $client->request('GET', '/es/recetas/' . $recipe->slug()->value());
        self::assertResponseIsSuccessful();
        self::assertSame(1, $client->getCrawler()->filter('link[hreflang="gl"]')->count());

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement("UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :id AND locale = 'gl'", ['id' => $recipe->id()->value()]);
        $client->request('GET', '/es/recetas/' . $recipe->slug()->value());
        self::assertResponseIsSuccessful();
        self::assertSame(0, $client->getCrawler()->filter('link[hreflang="gl"]')->count());
        $client->request('GET', '/gl/receitas/' . $slug . '?content_locale=gl');
        self::assertResponseStatusCodeSame(404);
    }

    public function testHiddenPreferredRecipeDoesNotRedirectToADifferentRecipeWithSameSlug(): void
    {
        $client = static::createClient();
        $owner = $this->user();
        $preferred = $this->publish($owner, 'Receta retirada');
        $alternate = $this->publish($owner, 'Receta alternativa');
        $slug = $preferred->slug()->value();
        $this->publishTranslation($alternate, $slug);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :id, 'hidden', CURRENT_TIMESTAMP)",
            ['id' => $preferred->id()->value()],
        );

        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/receitas/' . $slug);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/es/recetas/' . $slug . '?content_locale=gl');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Receita galega visible');
    }

    public function testMalformedTranslationWithExtraIngredientIsNotRenderedPublicly(): void
    {
        $client = static::createClient();
        $recipe = $this->publish($this->user(), 'Receta con datos localizados');
        $slug = 'traduccion-' . str_replace('-', '', $recipe->id()->value());
        $this->publishTranslation($recipe, $slug);
        $client->request('GET', '/gl/receitas/' . $slug);
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            "UPDATE recipe_localization SET ingredient_text = CAST(:text AS JSON) WHERE recipe_id = :id AND locale = 'gl'",
            ['id' => $recipe->id()->value(), 'text' => json_encode([
                ['position' => 1, 'reference' => 'ingrediente', 'preparation' => null],
                ['position' => 2, 'reference' => 'extra', 'preparation' => null],
            ], JSON_THROW_ON_ERROR)],
        );
        $client->request('GET', '/gl/receitas/' . $slug);
        self::assertResponseStatusCodeSame(404);
    }

    private function user(): UserRecord
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'localization-integrity-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function publish(UserRecord $user, string $title): Recipe
    {
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('public-localization-' . str_replace('-', '', $id->value())), $user->id(), $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return $recipe;
    }

    private function publishTranslation(Recipe $recipe, string $slug): void
    {
        static::getContainer()->get(RecipeLocalizationRepository::class)->save(new RecipeLocalization(
            $recipe->id(),
            1,
            'gl',
            Slug::fromString($slug),
            'Receita galega visible',
            'Receita de proba.',
            [['position' => 1, 'reference' => 'ingrediente', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Preparar.']],
        ));
        static::getContainer()->get(RecipeRepository::class)->publish($recipe, 1, 'gl');
    }
}
