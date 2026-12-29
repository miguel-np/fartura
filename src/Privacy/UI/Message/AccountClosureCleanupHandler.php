<?php

declare(strict_types=1);

namespace App\Privacy\UI\Message;

use App\Privacy\Application\Closure\AccountClosureCleanup;
use App\Privacy\Application\Closure\AccountClosureCleanupDispatcher;
use App\Privacy\Application\Closure\AccountClosureCleanupMessage;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AccountClosureCleanupHandler
{
    private const int BATCH_SIZE = 25;

    public function __construct(
        private AccountClosureCleanup $cleanup,
        private AccountClosureCleanupDispatcher $dispatcher,
    ) {}

    public function __invoke(AccountClosureCleanupMessage $message): void
    {
        $result = $this->cleanup->process($message->userId, self::BATCH_SIZE);
        if ($result->failed > 0) {
            throw new RuntimeException('Account closure cleanup retains pending tasks.');
        }
        if ($result->completed === self::BATCH_SIZE) {
            $this->dispatcher->dispatch($message->userId);
        }
    }
}
