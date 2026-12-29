<?php

declare(strict_types=1);

namespace App\Privacy\Infrastructure\Persistence\Doctrine;

use App\Privacy\Application\Closure\AccountClosureCleanupStore;
use App\Privacy\Application\Closure\CleanupTask;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use LogicException;

final readonly class DoctrineAccountClosureCleanupStore implements AccountClosureCleanupStore
{
    public function __construct(private Connection $connection) {}

    public function enqueue(string $userId, array $objectPaths): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Account closure cleanup requires an active transaction.');
        }
        foreach ($objectPaths as $path) {
            if (!CleanupTask::isMediaObjectPath($path)) {
                throw new InvalidArgumentException('Invalid account closure media path.');
            }
        }
        $this->connection->executeStatement(
            "INSERT INTO account_closure_cleanup (user_id, kind, object_path) VALUES (:user, 'sessions', '') ON CONFLICT DO NOTHING",
            ['user' => $userId],
        );
        if ([] !== $objectPaths) {
            $this->connection->executeStatement(
                "INSERT INTO account_closure_cleanup (user_id, kind, object_path)
                 SELECT :user, 'object', path FROM jsonb_array_elements_text(CAST(:paths AS jsonb)) AS paths(path)
                 ON CONFLICT DO NOTHING",
                ['user' => $userId, 'paths' => json_encode(array_values(array_unique($objectPaths)), JSON_THROW_ON_ERROR)],
            );
        }
    }

    public function pending(?string $userId, int $limit = 100): array
    {
        $parameters = ['limit' => max(1, min(500, $limit))];
        $sql = 'SELECT c.id, c.user_id::text AS user_id, c.kind, c.object_path FROM account_closure_cleanup c INNER JOIN app_user u ON u.id = c.user_id WHERE u.is_active = FALSE';
        if (null !== $userId) {
            $sql .= ' AND c.user_id = :user_id';
            $parameters['user_id'] = $userId;
        }
        $sql .= ' ORDER BY c.last_attempted_at ASC NULLS FIRST, c.id LIMIT :limit';

        return array_map(
            static fn(array $row): CleanupTask => new CleanupTask(
                ReadRow::integer($row, 'id', 1),
                ReadRow::string($row, 'user_id'),
                ReadRow::string($row, 'kind'),
                ReadRow::string($row, 'object_path'),
            ),
            $this->connection->fetchAllAssociative($sql, $parameters, ['limit' => ParameterType::INTEGER]),
        );
    }

    public function complete(CleanupTask $task): void
    {
        $this->connection->executeStatement(
            'DELETE FROM account_closure_cleanup WHERE id = :id AND user_id = :user_id AND kind = :kind AND object_path = :path',
            ['id' => $task->id, 'user_id' => $task->userId, 'kind' => $task->kind, 'path' => $task->objectPath],
        );
    }

    public function recordFailure(CleanupTask $task): void
    {
        $this->connection->executeStatement(
            'UPDATE account_closure_cleanup SET attempts = attempts + 1, last_attempted_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND kind = :kind AND object_path = :path',
            ['id' => $task->id, 'user_id' => $task->userId, 'kind' => $task->kind, 'path' => $task->objectPath],
        );
    }

}
