<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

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
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DoctrineRecipeLocalizationRepositoryTest extends KernelTestCase
{
    public function testSpanishAndGalicianTranslationsCanBePublishedAndListed(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord($userId, 'localized-' . bin2hex(random_bytes(4)) . '@example.test', 'placeholder'));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = $this->recipe($recipeId, $userId, 'empanada-es');
        $recipes = $container->get(RecipeRepository::class);
        $localizations = $container->get(RecipeLocalizationRepository::class);
        $spanishBefore = $localizations->countPublished('es');
        $galicianBefore = $localizations->countPublished('gl');
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->save($recipe);
        $localizations->publish($recipeId, 1, 'es');

        $localizations->save(new RecipeLocalization(
            $recipeId,
            1,
            'gl',
            Slug::fromString('empanada-gl'),
            'Empanada galega',
            'Unha empanada caseira.',
            [
                ['position' => 1, 'reference' => 'fariña', 'preparation' => null],
                ['position' => 2, 'reference' => 'bonito', 'preparation' => null],
            ],
            [
                ['position' => 1, 'instruction' => 'Amasar e estirar.'],
                ['position' => 2, 'instruction' => 'Encher e fornear.'],
            ],
        ));
        $localizations->publish($recipeId, 1, 'gl');

        self::assertSame('Tortilla', $localizations->findPublishedBySlug('es', 'empanada-es')?->title());
        self::assertSame('Empanada galega', $localizations->findPublishedBySlug('gl', 'empanada-gl')?->title());
        self::assertSame($spanishBefore + 1, $localizations->countPublished('es'));
        self::assertSame($galicianBefore + 1, $localizations->countPublished('gl'));
        self::assertTrue($localizations->slugIsInUse('es', 'empanada-es'));
        self::assertTrue($localizations->slugIsInUse('gl', 'empanada-gl'));
        self::assertSame('empanada-es', $localizations->reservedSlugForRecipe($recipeId, 'es'));
        self::assertSame('empanada-gl', $localizations->currentSlugForRecipe($recipeId, 'gl'));

        $sitemapSlugs = array_map(
            static fn($entry): string => $entry->slug,
            $localizations->findPublishedSitemapPage('gl', 50000, 0),
        );
        self::assertContains('empanada-gl', $sitemapSlugs);
    }

    public function testDraftLocalizedSlugRemainsReservedBeforeFirstPublication(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord($userId, 'draft-localized-slug-' . bin2hex(random_bytes(4)) . '@example.test', 'placeholder'));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = $this->recipe($recipeId, $userId, 'tortilla-es-' . bin2hex(random_bytes(4)));
        $recipes = $container->get(RecipeRepository::class);
        $localizations = $container->get(RecipeLocalizationRepository::class);
        $recipes->save($recipe);

        $localizations->save(new RecipeLocalization(
            $recipeId,
            1,
            'gl',
            Slug::fromString('tortilla-galega-draft-' . substr(str_replace('-', '', $recipeId->value()), -8)),
            'Tortilla galega',
            'Versión sen publicar.',
            [
                ['position' => 1, 'reference' => 'pataca', 'preparation' => null],
                ['position' => 2, 'reference' => 'ovo', 'preparation' => null],
            ],
            [
                ['position' => 1, 'instruction' => 'Cocer as patacas.'],
                ['position' => 2, 'instruction' => 'Mesturar co ovo.'],
            ],
        ));

        self::assertSame(
            'tortilla-galega-draft-' . substr(str_replace('-', '', $recipeId->value()), -8),
            $localizations->reservedSlugForRecipe($recipeId, 'gl'),
        );
        self::assertNull($localizations->findPublishedBySlug('gl', $localizations->reservedSlugForRecipe($recipeId, 'gl') ?? ''));
    }

    public function testPublishingNewLocalizedSlugPreservesOldSlugAsDirectAlias(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord($userId, 'slug-history-' . bin2hex(random_bytes(4)) . '@example.test', 'placeholder'));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = $this->recipe($recipeId, $userId, 'old-tortilla');
        $recipes = $container->get(RecipeRepository::class);
        $localizations = $container->get(RecipeLocalizationRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->save($recipe);
        $localizations->publish($recipeId, 1, 'es');

        $oldVersion = $recipe->versions()[0];
        $newVersion = RecipeVersion::draft(2, 'Tortilla nueva');
        $newVersion->addIngredient(new RecipeIngredient('patata', '500', 'g', null, 1, false));
        $newVersion->addStep(new RecipeStep(1, 'Cocer a lume lento.'));
        $recipe = Recipe::reconstitute($recipeId, Slug::fromString('new-tortilla'), $userId, [$oldVersion, $newVersion]);
        $recipes->save($recipe);
        $recipe->publishVersion(2);
        $recipes->save($recipe);
        $localizations->publish($recipeId, 2, 'es');

        self::assertNull($localizations->findPublishedBySlug('es', 'old-tortilla'));
        self::assertSame('new-tortilla', $localizations->currentPublishedSlugForAlias('es', 'old-tortilla'));
        self::assertSame('Tortilla nueva', $localizations->findPublishedBySlug('es', 'new-tortilla')?->title());
    }

    public function testLocalizedSlugIsUniqueWithinLocaleButMayRepeatAcrossLocales(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord($userId, 'unique-slug-' . bin2hex(random_bytes(4)) . '@example.test', 'placeholder'));
        $entityManager->flush();

        $recipes = $container->get(RecipeRepository::class);
        $localizations = $container->get(RecipeLocalizationRepository::class);
        $firstId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $first = $this->recipe($firstId, $userId, 'shared-slug');
        $recipes->save($first);
        $first->publishVersion(1);
        $recipes->save($first);
        $localizations->publish($firstId, 1, 'es');

        $localizations->save(new RecipeLocalization(
            $firstId,
            1,
            'gl',
            Slug::fromString('shared-slug'),
            'Receita compartida',
            null,
            [
                ['position' => 1, 'reference' => 'pataca', 'preparation' => null],
                ['position' => 2, 'reference' => 'ovo', 'preparation' => null],
            ],
            [
                ['position' => 1, 'instruction' => 'Cocer.'],
                ['position' => 2, 'instruction' => 'Mesturar.'],
            ],
        ));
        $localizations->publish($firstId, 1, 'gl');
        self::assertSame('shared-slug', $localizations->findPublishedBySlug('gl', 'shared-slug')?->slug()->value());

        $secondId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $second = $this->recipe($secondId, $userId, 'other-slug');
        $recipes->save($second);

        try {
            $localizations->save(new RecipeLocalization(
                $secondId,
                1,
                'gl',
                Slug::fromString('shared-slug'),
                'Outra receita',
                null,
                [
                    ['position' => 1, 'reference' => 'pataca', 'preparation' => null],
                    ['position' => 2, 'reference' => 'ovo', 'preparation' => null],
                ],
                [
                    ['position' => 1, 'instruction' => 'Cocer.'],
                    ['position' => 2, 'instruction' => 'Mesturar.'],
                ],
            ));
            self::fail('A localized slug reserved by another recipe must be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertNull($localizations->findForVersionAndLocale($secondId, 1, 'gl'));
        }
    }

    public function testSitemapQueriesExcludeGloballyHiddenPublishedRecipesFromListAndCount(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $userId = Uuid::v7()->toRfc4122();
        $entityManager->persist(new UserRecord($userId, 'sitemap-hidden-' . bin2hex(random_bytes(4)) . '@example.test', 'placeholder'));
        $entityManager->flush();

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = $this->recipe($recipeId, $userId, 'hidden-sitemap-' . bin2hex(random_bytes(4)));
        $recipes = $container->get(RecipeRepository::class);
        $localizations = $container->get(RecipeLocalizationRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->save($recipe);
        $localizations->publish($recipeId, 1, 'es');

        $slug = $localizations->findPublishedBySlug('es', $recipe->slug()->value())?->slug()->value();
        self::assertNotNull($slug);
        $countBeforeModeration = $localizations->countPublished('es');
        $slugsBeforeModeration = array_map(
            static fn($entry): string => $entry->slug,
            $localizations->findPublishedSitemapPage('es', 50000, 0),
        );
        self::assertContains($slug, $slugsBeforeModeration);

        $entityManager->getConnection()->executeStatement(
            "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at)
             VALUES ('recipe', :target_id, 'hidden', CURRENT_TIMESTAMP)",
            ['target_id' => $recipeId->value()],
        );

        self::assertSame($countBeforeModeration - 1, $localizations->countPublished('es'));
        $slugsAfterModeration = array_map(
            static fn($entry): string => $entry->slug,
            $localizations->findPublishedSitemapPage('es', 50000, 0),
        );
        self::assertNotContains($slug, $slugsAfterModeration);
    }

    private function recipe(RecipeId $id, string $authorId, string $slug): Recipe
    {
        $version = RecipeVersion::draft(1, 'Tortilla');
        $version->addIngredient(new RecipeIngredient('patata', '500', 'g', null, 1, false));
        $version->addIngredient(new RecipeIngredient('huevo', '4', 'ud', null, 2, false));
        $version->addStep(new RecipeStep(1, 'Cocer las patatas.'));
        $version->addStep(new RecipeStep(2, 'Mezclar con huevo.'));

        return Recipe::create($id, Slug::fromString($slug), $authorId, $version);
    }
}
