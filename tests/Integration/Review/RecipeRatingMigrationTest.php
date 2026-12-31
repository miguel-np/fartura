<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261231102000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class RecipeRatingMigrationTest extends KernelTestCase
{
    public function testMigrationRetainsEveryCommentAndOnlyLatestPreviouslyVisibleScorePerReader(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $schema = 'rating_migration_' . bin2hex(random_bytes(6));
        $connection->beginTransaction();
        try {
            // Build the pre-migration structure in a disposable transactional schema.
            $connection->executeStatement('CREATE SCHEMA ' . $schema);
            $connection->executeStatement('SET LOCAL search_path TO ' . $schema . ', public');
            $connection->executeStatement('CREATE TABLE app_user (id UUID PRIMARY KEY)');
            $connection->executeStatement('CREATE TABLE recipe (id UUID PRIMARY KEY)');
            $connection->executeStatement('CREATE TABLE recipe_review (id UUID PRIMARY KEY, user_id UUID NOT NULL, recipe_id UUID NOT NULL, rating SMALLINT NOT NULL, body TEXT, status VARCHAR(20) NOT NULL, created_at TIMESTAMP NOT NULL)');
            $connection->executeStatement('CREATE TABLE content_moderation (target_type TEXT, target_id UUID, visibility TEXT)');
            $connection->executeStatement('CREATE TABLE discovery_cache_revision (slot SMALLINT PRIMARY KEY, revision UUID NOT NULL)');
            $recipe = Uuid::v7()->toRfc4122();
            $reader = Uuid::v7()->toRfc4122();
            $hiddenReader = Uuid::v7()->toRfc4122();
            $connection->insert('recipe', ['id' => $recipe]);
            $connection->insert('app_user', ['id' => $reader]);
            $connection->insert('app_user', ['id' => $hiddenReader]);
            foreach ([[$reader, 1, 'published', false], [$reader, 4, 'approved', false], [$reader, 5, 'published', true], [$reader, 2, 'rejected', false], [$hiddenReader, 5, 'published', true]] as $index => [$user, $rating, $status, $hidden]) {
                $id = Uuid::v7()->toRfc4122();
                $connection->insert('recipe_review', ['id' => $id, 'user_id' => $user, 'recipe_id' => $recipe, 'rating' => $rating, 'body' => 'Original comment ' . $index, 'status' => $status, 'created_at' => sprintf('2026-12-01 12:00:%02d', $index)]);
                if ($hidden) {
                    $connection->insert('content_moderation', ['target_type' => 'review', 'target_id' => $id, 'visibility' => 'hidden']);
                }
            }
            $before = $connection->fetchAllAssociative('SELECT * FROM recipe_review ORDER BY created_at, id');
            require_once dirname(__DIR__, 3) . '/migrations/Version20261231102000.php';
            $migration = new Version20261231102000($connection, new NullLogger());
            self::assertTrue($migration->isTransactional());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            self::assertSame($before, $connection->fetchAllAssociative('SELECT * FROM recipe_review ORDER BY created_at, id'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_rating'));
            self::assertSame(4, (int) $connection->fetchOne('SELECT rating FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe', ['user' => $reader, 'recipe' => $recipe]));
            self::assertTrue((bool) $connection->fetchOne('SELECT comments_enabled FROM recipe WHERE id = :id', ['id' => $recipe]));
        } finally {
            $connection->rollBack();
        }
    }
}
