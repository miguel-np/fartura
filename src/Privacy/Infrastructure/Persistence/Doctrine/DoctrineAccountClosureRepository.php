<?php

declare(strict_types=1);

namespace App\Privacy\Infrastructure\Persistence\Doctrine;

use App\Privacy\Application\Closure\AccountClosureCleanupStore;
use App\Privacy\Application\Closure\AccountClosureConflict;
use App\Privacy\Application\Closure\AccountClosureRepository;
use App\Privacy\Application\Closure\CleanupTask;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use App\Shared\Security\AccountAnonymizer;
use Doctrine\DBAL\Connection;
use UnexpectedValueException;

final readonly class DoctrineAccountClosureRepository implements AccountClosureRepository
{
    public function __construct(
        private Connection $connection,
        private AccountAnonymizer $accounts,
        private AccountClosureCleanupStore $cleanup,
    ) {}

    public function close(string $userId, int $expectedSessionVersion): void
    {
        $this->connection->transactional(function () use ($userId, $expectedSessionVersion): void {
            if (!$this->accounts->anonymize($userId, $expectedSessionVersion)) {
                throw new AccountClosureConflict('Account confirmation is no longer current.');
            }

            $this->cleanup->enqueue($userId, $this->mediaPaths($this->connection, $userId));
            $this->removePrivateRecords($this->connection, $userId);
        });
    }

    private function removePrivateRecords(Connection $connection, string $userId): void
    {
        $parameters = ['user_id' => $userId];
        $connection->executeStatement(
            'UPDATE recipe SET cover_media_id = NULL WHERE cover_media_id IN (SELECT id FROM media_asset WHERE uploader_id = :user_id)',
            $parameters,
        );
        $connection->executeStatement(
            'DELETE FROM recipe_collection_item
             WHERE collection_id IN (SELECT id FROM recipe_collection WHERE user_id = :user_id)',
            $parameters,
        );
        $connection->executeStatement('DELETE FROM recipe_collection WHERE user_id = :user_id', $parameters);
        $connection->executeStatement('DELETE FROM recipe_favorite WHERE user_id = :user_id', $parameters);
        $connection->executeStatement('DELETE FROM recipe_rating WHERE user_id = :user_id', $parameters);
        $connection->executeStatement('DELETE FROM media_asset WHERE uploader_id = :user_id', $parameters);
        $connection->executeStatement('DELETE FROM user_security_token WHERE user_id = :user_id', $parameters);
        $connection->executeStatement(
            "UPDATE product_analytics_event SET user_id = NULL, actor_type = 'anonymous' WHERE user_id = :user_id",
            $parameters,
        );
    }

    /** @return list<string> */
    private function mediaPaths(Connection $connection, string $userId): array
    {
        $paths = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id::text AS id, original_path, variants FROM media_asset WHERE uploader_id = :user_id ORDER BY id',
            ['user_id' => $userId],
        ) as $row) {
            $id = ReadRow::string($row, 'id');
            $original = ReadRow::string($row, 'original_path');
            if (!CleanupTask::isMediaObjectPath($original) || !str_starts_with($original, 'recipes/original/' . $id . '.')) {
                throw new UnexpectedValueException('Invalid owned media original path.');
            }
            $paths[] = $original;
            $expected = [];
            foreach (['thumb', 'medium', 'large'] as $name) {
                $expected[$name] = sprintf('recipes/variants/%s/%s.webp', $id, $name);
            }
            $variants = json_decode(ReadRow::string($row, 'variants'), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($variants)) {
                throw new UnexpectedValueException('Invalid owned media variants.');
            }
            foreach ($variants as $name => $variant) {
                if (!is_array($variant) || !isset($expected[$name]) || ($variant['path'] ?? null) !== $expected[$name]) {
                    throw new UnexpectedValueException('Invalid owned media variant path.');
                }
            }
            // A worker might have written a variant before persisting its manifest.
            foreach ($expected as $path) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }
}
