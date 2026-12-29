<?php

declare(strict_types=1);

namespace App\Privacy\Infrastructure\Messenger;

use App\Privacy\Application\Closure\AccountClosureCleanupDispatcher;
use App\Privacy\Application\Closure\AccountClosureCleanupMessage;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class MessengerAccountClosureCleanupDispatcher implements AccountClosureCleanupDispatcher
{
    public function __construct(private MessageBusInterface $bus) {}

    public function dispatch(string $userId): void
    {
        $this->bus->dispatch(new AccountClosureCleanupMessage($userId));
    }
}
