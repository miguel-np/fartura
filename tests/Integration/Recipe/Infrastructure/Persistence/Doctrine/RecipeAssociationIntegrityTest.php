<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261229134000;
use DoctrineMigrations\Version20261230165000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class RecipeAssociationIntegrityTest extends KernelTestCase
{
    #[DataProvider('invalidAssociations')]
    public function testPostgresRejectsInconsistentAssociations(string $case): void
    {
        [$connection, $first, $second] = $this->fixtures();
        $localization = $this->localize($connection, $first['recipe'], $first['version']);
        $connection->update('recipe', ['cover_media_id' => $first['media']], ['id' => $first['recipe']]);

        $this->expectException(ForeignKeyConstraintViolationException::class);
        match ($case) {
            'localization insert' => $this->localize($connection, $first['recipe'], $second['version'], 'gl'),
            'localization update' => $connection->update('recipe_localization', ['recipe_id' => $second['recipe']], ['id' => $localization]),
            'version move' => $connection->update('recipe_version', ['recipe_id' => $second['recipe']], ['id' => $first['version']]),
            'cover update' => $connection->update('recipe', ['cover_media_id' => $second['media']], ['id' => $first['recipe']]),
            'pending cover update' => $connection->update('recipe', ['pending_cover_media_id' => $second['media']], ['id' => $first['recipe']]),
            'cover owner move' => $connection->update('media_asset', ['uploader_id' => $second['owner']], ['id' => $first['media']]),
            'recipe author move' => $connection->update('recipe', ['author_id' => $second['owner']], ['id' => $first['recipe']]),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function invalidAssociations(): iterable
    {
        foreach (['localization insert', 'localization update', 'version move', 'cover update', 'pending cover update', 'cover owner move', 'recipe author move'] as $name) {
            yield $name => [$name];
        }
    }

    public function testValidAssociationsRetainCascadeAndOptionalCoverSemantics(): void
    {
        [$connection, $first, $second] = $this->fixtures();
        $firstLocalization = $this->localize($connection, $first['recipe'], $first['version']);
        $secondLocalization = $this->localize($connection, $second['recipe'], $second['version']);
        $connection->update('recipe', ['cover_media_id' => $first['media'], 'pending_cover_media_id' => $first['media']], ['id' => $first['recipe']]);
        self::assertSame($first['media'], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));

        $connection->delete('media_asset', ['id' => $first['media']]);
        self::assertSame($first['owner'], $connection->fetchOne('SELECT author_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
        self::assertNull($connection->fetchOne('SELECT cover_media_id FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
        self::assertNull($connection->fetchOne('SELECT pending_cover_media_id FROM recipe WHERE id = :id', ['id' => $first['recipe']]));

        $connection->delete('recipe_version', ['id' => $first['version']]);
        self::assertFalse($connection->fetchOne('SELECT 1 FROM recipe_localization WHERE id = :id', ['id' => $firstLocalization]));
        self::assertNotFalse($connection->fetchOne('SELECT 1 FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
        $connection->delete('recipe', ['id' => $second['recipe']]);
        self::assertFalse($connection->fetchOne('SELECT 1 FROM recipe_localization WHERE id = :id', ['id' => $secondLocalization]));
        self::assertFalse($connection->fetchOne('SELECT 1 FROM recipe_version WHERE id = :id', ['id' => $second['version']]));
        self::assertNotFalse($connection->fetchOne('SELECT 1 FROM media_asset WHERE id = :id', ['id' => $second['media']]));
    }

    public function testMigrationPreflightPreservesDataAndRollbackRestoresValidConstraints(): void
    {
        [$connection, $first, $second] = $this->fixtures();
        // Transactional DDL in the isolated test database; always restore the original schema.
        $connection->beginTransaction();
        try {
            // The new pending-cover FK depends on the owner constraint: unwind later migrations first,
            // as Doctrine does on an actual downgrade. Rollback restores the full current schema.
            $this->executePendingCoverMigration($connection, false);
            $this->executeMigration($connection, false);
            $invalidLocalization = $this->localize($connection, $first['recipe'], $second['version']);
            $this->assertMigrationPreflightFails($connection, 'incompatible versions');
            self::assertSame($second['version'], $connection->fetchOne('SELECT version_id::text FROM recipe_localization WHERE id = :id', ['id' => $invalidLocalization]));
            $connection->delete('recipe_localization', ['id' => $invalidLocalization]);

            $connection->update('recipe', ['cover_media_id' => $second['media']], ['id' => $first['recipe']]);
            $this->assertMigrationPreflightFails($connection, 'incompatible owners');
            self::assertSame($second['media'], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));

            $connection->update('recipe', ['cover_media_id' => $first['media']], ['id' => $first['recipe']]);
            $validLocalization = $this->localize($connection, $first['recipe'], $first['version']);
            $this->executeMigration($connection, true);
            self::assertSame($first['version'], $connection->fetchOne('SELECT version_id::text FROM recipe_localization WHERE id = :id', ['id' => $validLocalization]));
            self::assertSame($first['media'], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
            self::assertSame($first['owner'], $connection->fetchOne('SELECT author_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
            $this->expectException(ForeignKeyConstraintViolationException::class);
            $connection->transactional(fn() => $connection->update('recipe', ['cover_media_id' => $second['media']], ['id' => $first['recipe']]));
        } finally {
            $connection->rollBack();
        }
    }

    public function testPendingCoverMigrationIsAdditiveAndRetainsCurrentCoverAcrossRollback(): void
    {
        [$connection, $first] = $this->fixtures();
        $connection->update('recipe', ['cover_media_id' => $first['media'], 'pending_cover_media_id' => $first['media']], ['id' => $first['recipe']]);
        $connection->beginTransaction();
        try {
            $this->executePendingCoverMigration($connection, false);
            self::assertSame($first['media'], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
            $this->executePendingCoverMigration($connection, true);
            self::assertNull($connection->fetchOne('SELECT pending_cover_media_id FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
            self::assertSame($first['media'], $connection->fetchOne('SELECT cover_media_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
        } finally {
            $connection->rollBack();
        }
        self::assertSame($first['media'], $connection->fetchOne('SELECT pending_cover_media_id::text FROM recipe WHERE id = :id', ['id' => $first['recipe']]));
    }

    private function executePendingCoverMigration(Connection $connection, bool $up): void
    {
        require_once dirname(__DIR__, 6) . '/migrations/Version20261230165000.php';
        $migration = new Version20261230165000($connection, new NullLogger());
        self::assertTrue($migration->isTransactional());
        if ($up) {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function assertMigrationPreflightFails(Connection $connection, string $message): void
    {
        try {
            $connection->transactional(fn() => $this->executeMigration($connection, true));
            self::fail('Incompatible legacy data must abort migration.');
        } catch (DriverException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function executeMigration(Connection $connection, bool $up): void
    {
        require_once dirname(__DIR__, 6) . '/migrations/Version20261229134000.php';
        $migration = new Version20261229134000($connection, new NullLogger());
        self::assertTrue($migration->isTransactional());
        if ($up) {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /** @return array{Connection, array{owner:string,recipe:string,version:string,media:string}, array{owner:string,recipe:string,version:string,media:string}} */
    private function fixtures(): array
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $first = $this->fixture($manager, 1);
        $second = $this->fixture($manager, 2);

        return [$connection, $first, $second];
    }

    /** @return array{owner:string,recipe:string,version:string,media:string} */
    private function fixture(EntityManagerInterface $manager, int $number): array
    {
        $owner = Uuid::v7()->toRfc4122();
        $recipe = Uuid::v7()->toRfc4122();
        $version = Uuid::v7()->toRfc4122();
        $media = Uuid::v7()->toRfc4122();
        $manager->persist(new UserRecord($owner, 'association-' . $owner . '@example.test', 'placeholder'));
        $manager->flush();
        $connection = $manager->getConnection();
        $connection->insert('recipe', ['id' => $recipe, 'slug' => 'association-' . $recipe, 'author_id' => $owner]);
        $connection->insert('recipe_version', ['id' => $version, 'recipe_id' => $recipe, 'version_number' => $number, 'status' => 'draft', 'title' => 'Synthetic recipe']);
        $connection->insert('media_asset', [
            'id' => $media, 'uploader_id' => $owner, 'original_path' => 'synthetic/' . $media,
            'mime_type' => 'image/png', 'width' => 1, 'height' => 1, 'byte_size' => 1,
            'status' => 'pending', 'variants' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);

        return ['owner' => $owner, 'recipe' => $recipe, 'version' => $version, 'media' => $media];
    }

    private function localize(Connection $connection, string $recipe, string $version, string $locale = 'es'): string
    {
        $id = Uuid::v7()->toRfc4122();
        $connection->insert('recipe_localization', [
            'id' => $id, 'recipe_id' => $recipe, 'version_id' => $version, 'locale' => $locale,
            'slug' => 'localized-' . $id, 'title' => 'Synthetic localization', 'ingredient_text' => '[]', 'step_text' => '[]',
        ]);

        return $id;
    }
}
