<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

use App\Media\Application\Port\ObjectStorage;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class AccountClosureCleanup
{
    public function __construct(
        private AccountClosureCleanupStore $store,
        private ObjectStorage $storage,
        private AccountSessionRevoker $sessions,
        private LoggerInterface $logger,
    ) {}

    public function process(?string $userId = null, int $limit = 100): CleanupResult
    {
        $completed = 0;
        $failed = 0;
        foreach ($this->store->pending($userId, $limit) as $task) {
            try {
                match ($task->kind) {
                    'sessions' => $this->sessions->revokeAll($task->userId),
                    'object' => $this->storage->delete($task->objectPath),
                };
                $this->store->complete($task);
                ++$completed;
            } catch (Throwable $exception) {
                ++$failed;
                $this->store->recordFailure($task);
                $this->logger->warning('Account closure cleanup remains pending.', [
                    'task_id' => $task->id,
                    'kind' => $task->kind,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return new CleanupResult($completed, $failed);
    }
}
