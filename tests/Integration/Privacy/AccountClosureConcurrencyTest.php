<?php

declare(strict_types=1);

namespace App\Tests\Integration\Privacy;

use App\User\Infrastructure\Persistence\Doctrine\DoctrineAccountActivityLock;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class AccountClosureConcurrencyTest extends KernelTestCase
{
    public function testMediaWorkLocksTheAccountAndRejectsWorkAfterDeactivation(): void
    {
        self::bootKernel();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->user($manager);
        $connection = $manager->getConnection();
        $second = DriverManager::getConnection($connection->getParams());
        $lock = new DoctrineAccountActivityLock($connection);
        try {
            $result = $lock->whileActive($owner->id(), static function () use ($second, $owner): string {
                try {
                    $second->fetchOne('SELECT 1 FROM app_user WHERE id = :id FOR UPDATE NOWAIT', ['id' => $owner->id()]);
                    self::fail('Account closure must wait for active media work.');
                } catch (DriverException $exception) {
                    self::assertSame('55P03', $exception->getSQLState());
                }

                return 'processed';
            });
            self::assertSame('processed', $result);
            self::assertSame(1, (int) $second->fetchOne('SELECT 1 FROM app_user WHERE id = :id FOR UPDATE NOWAIT', ['id' => $owner->id()]));
        } finally {
            $second->close();
        }
        $owner->deactivate();
        $manager->flush();
        self::assertNull($lock->whileActive($owner->id(), static function (): never {
            self::fail('Inactive account work must not be executed.');
        }));
    }

    public function testLateOwnedRecordsAreRejectedAndAnalyticsRemainsAnonymous(): void
    {
        self::bootKernel();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->user($manager);
        $other = $this->user($manager);
        $connection = $manager->getConnection();
        $assetId = Uuid::v7()->toRfc4122();
        $recipeId = Uuid::v7()->toRfc4122();
        $connection->insert('recipe', ['id' => $recipeId, 'slug' => 'privacy-lock-' . $recipeId, 'author_id' => $other->id()]);
        $owner->deactivate();
        $manager->flush();

        $attempts = [
            ['recipe_favorite', ['user_id' => $owner->id(), 'recipe_id' => $recipeId, 'created_at' => '2026-01-01 00:00:00']],
            ['recipe_collection', ['id' => Uuid::v7()->toRfc4122(), 'user_id' => $owner->id(), 'name' => 'Late', 'created_at' => '2026-01-01 00:00:00']],
            ['recipe_review', ['id' => Uuid::v7()->toRfc4122(), 'user_id' => $owner->id(), 'recipe_id' => $recipeId, 'rating' => 5, 'status' => 'published', 'created_at' => '2026-01-01 00:00:00']],
            ['content_report', ['id' => Uuid::v7()->toRfc4122(), 'reporter_id' => $owner->id(), 'target_type' => 'recipe', 'target_id' => $recipeId, 'reason' => 'other', 'created_at' => '2026-01-01 00:00:00']],
            ['user_security_token', ['id' => Uuid::v7()->toRfc4122(), 'user_id' => $owner->id(), 'token_type' => 'password_reset', 'token_hash' => hash('sha256', $assetId), 'expires_at' => '2026-01-02 00:00:00', 'created_at' => '2026-01-01 00:00:00']],
            ['recipe', ['id' => Uuid::v7()->toRfc4122(), 'slug' => 'late-' . $assetId, 'author_id' => $owner->id()]],
            ['media_asset', ['id' => $assetId, 'uploader_id' => $owner->id(), 'original_path' => 'recipes/original/' . $assetId . '.png', 'mime_type' => 'image/png', 'width' => 8, 'height' => 8, 'byte_size' => 32, 'status' => 'pending', 'variants' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']],
        ];
        foreach ($attempts as [$table, $values]) {
            try {
                $connection->insert($table, $values);
                self::fail('A closed account cannot create a new owned record in ' . $table);
            } catch (DriverException $exception) {
                self::assertSame('23514', $exception->getSQLState());
                self::assertStringContainsString('Account is unavailable.', $exception->getMessage());
            }
        }

        $eventId = Uuid::v7()->toRfc4122();
        $connection->insert('product_analytics_event', [
            'id' => $eventId, 'event_name' => 'recipe_opened', 'schema_version' => 1,
            'actor_type' => 'user', 'user_id' => $owner->id(), 'session_hash' => hash('sha256', $eventId),
            'properties' => '{}', 'occurred_at' => '2026-01-01 00:00:00',
        ]);
        $event = $connection->fetchAssociative('SELECT user_id, actor_type FROM product_analytics_event WHERE id = :id', ['id' => $eventId]);
        self::assertSame(['user_id' => null, 'actor_type' => 'anonymous'], $event);
    }

    public function testRemovedMediaCannotBecomeADanglingCover(): void
    {
        self::bootKernel();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->user($manager);
        $connection = $manager->getConnection();
        $assetId = Uuid::v7()->toRfc4122();
        $recipeId = Uuid::v7()->toRfc4122();
        $connection->insert('media_asset', ['id' => $assetId, 'uploader_id' => $owner->id(), 'original_path' => 'recipes/original/' . $assetId . '.png', 'mime_type' => 'image/png', 'width' => 8, 'height' => 8, 'byte_size' => 32, 'status' => 'ready', 'variants' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $connection->insert('recipe', ['id' => $recipeId, 'slug' => 'cover-fk-' . $recipeId, 'author_id' => $owner->id(), 'cover_media_id' => $assetId]);
        $connection->delete('media_asset', ['id' => $assetId]);
        self::assertNull($connection->fetchOne('SELECT cover_media_id FROM recipe WHERE id = :id', ['id' => $recipeId]));
        try {
            $connection->update('recipe', ['cover_media_id' => $assetId], ['id' => $recipeId]);
            self::fail('A removed asset must not be reattached by a stale request.');
        } catch (DriverException $exception) {
            self::assertSame('23503', $exception->getSQLState());
        }
    }

    private function user(EntityManagerInterface $manager): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'closure-concurrency-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($user);
        $manager->flush();

        return $user;
    }
}
