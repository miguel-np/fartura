<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Discovery\Application\Ranking\DeterministicRankingPolicy;
use App\Discovery\Application\Ranking\RankingPolicy;
use App\Discovery\Application\Ranking\RankingProfile;
use App\Discovery\Application\Ranking\RankingSignal;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\Infrastructure\Persistence\Doctrine\DoctrineHomeDiscoveryQuery;
use App\Search\Infrastructure\Persistence\PostgresRecipeSearch;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class DoctrineHomeDiscoveryQualityTest extends KernelTestCase
{
    public function testQualityUsesActualIngredientAndStepAvailability(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $author = new UserRecord(Uuid::v7()->toRfc4122(), 'quality-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($author);
        $manager->flush();
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Synthetic ranking quality');
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('quality-' . $id->value()), $author->id(), $version);
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $connection->executeStatement("UPDATE recipe_localization SET modified_at = '2100-01-01' WHERE recipe_id = :id", ['id' => $id->value()]);

        // Observe the actual ranking port's inputs while still running the production ranking policy.
        $policy = new class implements RankingPolicy {
            /** @var array<string, float|null> */
            public array $quality = [];

            public function rank(array $candidates, RankingProfile $profile): array
            {
                foreach ($candidates as $candidate) {
                    $this->quality[$candidate->id] = $candidate->signal(RankingSignal::Quality);
                }

                return (new DeterministicRankingPolicy())->rank($candidates, $profile);
            }
        };
        $query = new DoctrineHomeDiscoveryQuery($connection, $policy, new ArrayAdapter());
        $search = new PostgresRecipeSearch($connection, $policy);
        try {
            $query->related('es', Uuid::v7()->toRfc4122());
            $complete = $policy->quality[$id->value()] ?? null;
            self::assertIsFloat($complete);

            $search->search('Synthetic ranking quality');
            $searchComplete = $policy->quality[$id->value()] ?? null;
            self::assertIsFloat($searchComplete);

            // A legacy or inconsistent published version is representable in the database.
            $versionId = $connection->fetchOne('SELECT id FROM recipe_version WHERE recipe_id = :id', ['id' => $id->value()]);
            self::assertIsString($versionId);
            self::assertSame(1, $connection->delete('recipe_ingredient', ['version_id' => $versionId]));
            $query->related('es', Uuid::v7()->toRfc4122());
            self::assertEqualsWithDelta($complete - 0.075, $policy->quality[$id->value()] ?? -1.0, 0.00001);
            $search->search('Synthetic ranking quality');
            self::assertEqualsWithDelta($searchComplete - 0.075, $policy->quality[$id->value()] ?? -1.0, 0.00001);
            self::assertSame(1, $connection->delete('recipe_step', ['version_id' => $versionId]));
            $query->related('es', Uuid::v7()->toRfc4122());
            self::assertEqualsWithDelta($complete - 0.15, $policy->quality[$id->value()] ?? -1.0, 0.00001);
            $search->search('Synthetic ranking quality');
            self::assertEqualsWithDelta($searchComplete - 0.15, $policy->quality[$id->value()] ?? -1.0, 0.00001);
        } finally {
            $connection->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id', ['id' => $id->value()]);
        }
    }
}
