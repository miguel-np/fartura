<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Analytics\Application\AuthorEngagementReport;
use App\Recipe\Application\Query\PublicAuthorRecipesQuery;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Search\Application\Port\SearchEngine;
use App\Tests\Support\FunctionalWebTestCase;
use App\Tests\Support\LegacyRecipeAssociationFixture;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class PublicRecipeListingIntegrityTest extends FunctionalWebTestCase
{
    public function testListingsRequireThePublishedVersionToBelongToTheRecipe(): void
    {
        static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $author = $this->user($manager);
        $other = $this->user($manager);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);
        $first = $this->publish($recipes, $author, 'Receta original');
        $second = $this->publish($recipes, $other, 'Outra receita');
        $title = 'Tradución independente ' . bin2hex(random_bytes(6));
        $localizations->save(new RecipeLocalization(
            $first->id(),
            1,
            'gl',
            Slug::fromString('traducion-' . str_replace('-', '', $first->id()->value())),
            $title,
            'Receita galega.',
            [['position' => 1, 'reference' => 'ingrediente', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Preparar.']],
        ));
        $recipes->publish($first, 1, 'gl');
        $search = static::getContainer()->get(SearchEngine::class);
        $byAuthor = static::getContainer()->get(PublicAuthorRecipesQuery::class);
        $engagement = static::getContainer()->get(AuthorEngagementReport::class);
        $connection = $manager->getConnection();

        $found = $search->search($title, 'gl');
        self::assertSame([$first->id()->value()], array_column($found, 'recipe_id'));
        self::assertSame(1, $byAuthor->countVisiblePublished($author->id()));
        $cards = $byAuthor->findVisiblePublished($author->id(), 'gl', 20, 0);
        self::assertCount(1, $cards);
        self::assertSame($title, $cards[0]->title);
        $eventId = Uuid::v7()->toRfc4122();
        $connection->insert('product_analytics_event', [
            'id' => $eventId, 'event_name' => 'recipe_impression', 'schema_version' => 1,
            'actor_type' => 'anonymous', 'user_id' => null, 'session_hash' => hash('sha256', $eventId),
            'properties' => json_encode(['recipe_id' => $first->id()->value()], JSON_THROW_ON_ERROR),
            'occurred_at' => (new DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
        ]);
        $metrics = $engagement->forAuthor($author->id(), new DateTimeImmutable('-30 days'), new DateTimeImmutable());
        self::assertSame(1, $metrics['summary']['published_recipes']);
        self::assertSame(1, $metrics['summary']['impressions']);

        LegacyRecipeAssociationFixture::withLegacyLocalizationRelation($connection, function () use ($connection, $first, $second, $search, $title, $byAuthor, $author, $engagement): void {
            // Model a mismatched localization/version relation, using synthetic data only.
            $connection->executeStatement("UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :id AND locale = 'es'", ['id' => $first->id()->value()]);
            $connection->executeStatement(
                "UPDATE recipe_localization SET version_id = (SELECT id FROM recipe_version WHERE recipe_id = :other AND status = 'published') WHERE recipe_id = :id AND locale = 'gl'",
                ['id' => $first->id()->value(), 'other' => $second->id()->value()],
            );

            self::assertSame([], $search->search($title, 'gl'));
            self::assertSame(0, $byAuthor->countVisiblePublished($author->id()));
            self::assertSame([], $byAuthor->findVisiblePublished($author->id(), 'gl', 20, 0));
            $metrics = $engagement->forAuthor($author->id(), new DateTimeImmutable('-30 days'), new DateTimeImmutable());
            self::assertSame(0, $metrics['summary']['published_recipes']);
            self::assertSame(0, $metrics['summary']['impressions']);
        });
        self::assertSame(1, $byAuthor->countVisiblePublished($author->id()));
    }

    private function user(EntityManagerInterface $manager): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'listing-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function publish(RecipeRepository $recipes, UserRecord $owner, string $title): Recipe
    {
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('listing-' . str_replace('-', '', $id->value())), $owner->id(), $version);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');

        return $recipe;
    }
}
