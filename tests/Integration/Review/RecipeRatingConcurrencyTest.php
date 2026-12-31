<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Review\Application\CommunityService;
use App\Review\Application\OpinionsClosed;
use App\Review\Infrastructure\Persistence\Doctrine\DoctrineRecipeOpinionSettings;
use App\Review\Infrastructure\Persistence\Doctrine\DoctrineRecipeRatingRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class RecipeRatingConcurrencyTest extends KernelTestCase
{
    public function testRatingUpsertAndClosingOpinionsSerializeCompetingWriters(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'rating-owner-' . bin2hex(random_bytes(5)) . '@example.test', 'placeholder');
        $reader = new UserRecord(Uuid::v7()->toRfc4122(), 'rating-reader-' . bin2hex(random_bytes(5)) . '@example.test', 'placeholder');
        $manager->persist($owner);
        $manager->persist($reader);
        $manager->flush();
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Synthetic rating race');
        $version->addIngredient(new RecipeIngredient('patata', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('rating-race-' . $id->value()), $owner->id(), $version);
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $second = DriverManager::getConnection($connection->getParams());
        $firstRatings = new DoctrineRecipeRatingRepository($connection);
        $secondRatings = new DoctrineRecipeRatingRepository($second);
        $firstOpinions = new DoctrineRecipeOpinionSettings($connection);
        $secondOpinions = new DoctrineRecipeOpinionSettings($second);
        try {
            $second->executeStatement("SET lock_timeout = '150ms'");
            $connection->beginTransaction();
            self::assertTrue($firstRatings->save($reader->id(), $id->value(), 5));
            try {
                $secondRatings->save($reader->id(), $id->value(), 2);
                self::fail('A conflicting score must wait for the first transaction.');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }
            $connection->commit();
            self::assertTrue($secondRatings->save($reader->id(), $id->value(), 2));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_rating WHERE recipe_id = :recipe', ['recipe' => $id->value()]));
            self::assertSame(2, $firstRatings->find($reader->id(), $id->value()));

            $connection->beginTransaction();
            self::assertTrue($firstOpinions->lockState($id->value()));
            try {
                $secondOpinions->setOwned($id->value(), $owner->id(), false);
                self::fail('Closing comments must wait while a comment transaction holds the recipe lock.');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }
            $connection->commit();
            self::assertTrue($secondOpinions->setOwned($id->value(), $owner->id(), false));
            try {
                self::getContainer()->get(CommunityService::class)->addReview($reader->id(), $id->value(), 1, 'Stale comment');
                self::fail('Closed opinions must refuse an old combined submission.');
            } catch (OpinionsClosed) {
                self::assertSame(2, $firstRatings->find($reader->id(), $id->value()));
            }
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE recipe_id = :recipe', ['recipe' => $id->value()]));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $second->close();
            $connection->delete('recipe', ['id' => $id->value()]);
            $connection->delete('app_user', ['id' => $reader->id()]);
            $connection->delete('app_user', ['id' => $owner->id()]);
        }
    }
}
