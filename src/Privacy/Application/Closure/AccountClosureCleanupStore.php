<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

interface AccountClosureCleanupStore
{
    /**
     * Persist tasks within the same transaction that anonymizes the account.
     *
     * @param list<string> $objectPaths
     */
    public function enqueue(string $userId, array $objectPaths): void;

    /** @return list<CleanupTask> */
    public function pending(?string $userId, int $limit = 100): array;

    public function complete(CleanupTask $task): void;

    public function recordFailure(CleanupTask $task): void;
}
