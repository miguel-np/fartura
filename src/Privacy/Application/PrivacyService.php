<?php

declare(strict_types=1);

namespace App\Privacy\Application;

use App\Privacy\Application\Closure\AccountClosureCleanupDispatcher;
use App\Privacy\Application\Closure\AccountClosureRepository;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class PrivacyService
{
    public function __construct(
        private AccountClosureRepository $accounts,
        private AccountClosureCleanupDispatcher $dispatcher,
        private LoggerInterface $logger,
    ) {}

    public function deleteAccount(string $userId, int $expectedSessionVersion): void
    {
        $this->accounts->close($userId, $expectedSessionVersion);

        try {
            $this->dispatcher->dispatch($userId);
        } catch (Throwable $exception) {
            // The account and the cleanup obligations have already been committed.
            $this->logger->error('Account closure cleanup dispatch failed; durable tasks remain pending.', [
                'user_id' => $userId,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
