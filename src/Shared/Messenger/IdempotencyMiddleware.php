<?php

declare(strict_types=1);

namespace App\Shared\Messenger;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    public function __construct(
        private IdempotencyStore $store,
        private LoggerInterface $logger,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();

        if (
            null === $envelope->last(ReceivedStamp::class)
            || !$message instanceof IdempotentMessage
        ) {
            return $stack->next()->handle($envelope, $stack);
        }

        $businessKey = trim($message->idempotencyKey());
        if ('' === $businessKey) {
            throw new \InvalidArgumentException(sprintf(
                'Idempotent message %s must provide a non-empty idempotency key.',
                $message::class,
            ));
        }

        $key = $message::class . ':' . $businessKey;
        $claim = $this->store->claim($key, $message::class);

        if (null === $claim) {
            $this->logger->info('Messenger duplicate delivery skipped.', [
                'message_class' => $message::class,
                'idempotency_key' => $key,
            ]);

            return $envelope;
        }

        $context = [
            'message_class' => $message::class,
            'idempotency_key' => $key,
            'correlation_id' => $claim->correlationId,
            'attempt_id' => $claim->attemptId,
            'attempt' => $claim->attempt,
        ];

        $this->logger->info('Messenger job processing started.', $context);

        try {
            $result = $stack->next()->handle($envelope, $stack);
            $this->store->complete($key);

            $this->logger->info('Messenger job processing completed.', $context);

            return $result;
        } catch (\Throwable $exception) {
            try {
                $this->store->fail($key, $exception::class);
            } catch (\Throwable $storageException) {
                $this->logger->critical('Messenger job failure state could not be persisted.', $context + [
                    'exception_class' => $storageException::class,
                ]);
            }

            $this->logger->error('Messenger job processing failed.', $context + [
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }
    }
}
