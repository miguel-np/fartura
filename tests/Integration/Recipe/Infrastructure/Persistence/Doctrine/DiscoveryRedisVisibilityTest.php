<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DiscoveryRedisVisibilityTest extends KernelTestCase
{
    public function testCommittedModerationInvalidatesRedisButRollbackDoesNotHideContent(): void
    {
        [$connection, $recipe, $query] = $this->fixture();
        $writer = DriverManager::getConnection($connection->getParams());
        try {
            self::assertTrue($this->isVisible($query, $recipe));
            $writer->beginTransaction();
            $this->hide($writer, $recipe);
            self::assertTrue($this->isVisible($query, $recipe));
            $writer->rollBack();
            self::assertTrue($this->isVisible($query, $recipe));

            $writer->beginTransaction();
            $this->hide($writer, $recipe);
            $writer->commit();
            self::assertFalse($this->isVisible($query, $recipe));
            $writer->delete('content_moderation', ['target_type' => 'recipe', 'target_id' => $recipe]);
            self::assertTrue($this->isVisible($query, $recipe));
            $writer->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id', ['id' => $recipe]);
            self::assertFalse($this->isVisible($query, $recipe));
        } finally {
            if ($writer->isTransactionActive()) {
                $writer->rollBack();
            }
            $writer->close();
            $connection->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id', ['id' => $recipe]);
        }
    }

    public function testIncompleteRevisionInventoryCannotServeHiddenContentFromCache(): void
    {
        [$connection, $recipe, $query] = $this->fixture();
        $slot = (int) $connection->fetchOne('SELECT pg_backend_pid() % 64');
        try {
            self::assertSame(1, $connection->delete('discovery_cache_revision', ['slot' => $slot]));
            self::assertTrue($this->isVisible($query, $recipe));
            $this->hide($connection, $recipe);
            self::assertFalse($this->isVisible($query, $recipe));
        } finally {
            $connection->executeStatement('INSERT INTO discovery_cache_revision(slot,revision) VALUES (:slot,gen_random_uuid()) ON CONFLICT(slot) DO UPDATE SET revision=gen_random_uuid()', ['slot' => $slot]);
            $connection->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id', ['id' => $recipe]);
        }
    }

    /** @return array{Connection, string, HomeDiscoveryQuery} */
    private function fixture(): array
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $author = new UserRecord(Uuid::v7()->toRfc4122(), 'discovery-cache-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($author);
        $manager->flush();
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Synthetic discovery cache');
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('cache-' . $id->value()), $author->id(), $version);
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $connection = $manager->getConnection();
        $connection->executeStatement("UPDATE recipe_localization SET modified_at = '2100-01-01' WHERE recipe_id = :id", ['id' => $id->value()]);

        return [$connection, $id->value(), self::getContainer()->get(HomeDiscoveryQuery::class)];
    }

    private function hide(Connection $connection, string $recipe): void
    {
        $connection->executeStatement("INSERT INTO content_moderation(target_type,target_id,visibility,updated_at) VALUES ('recipe',:id,'hidden',CURRENT_TIMESTAMP)", ['id' => $recipe]);
    }

    private function isVisible(HomeDiscoveryQuery $query, string $recipe): bool
    {
        $home = $query->find('es');

        return in_array($recipe, array_column([...$home->latest, ...$home->topRated, ...$home->different], 'id'), true);
    }
}
