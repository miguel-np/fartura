<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Messenger;

use App\Shared\Messenger\IdempotencyClaim;
use App\Shared\Messenger\IdempotencyMiddleware;
use App\Shared\Messenger\IdempotencyStore;
use App\Shared\Messenger\IdempotentMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class IdempotencyMiddlewareTest extends TestCase
{
    public function testFailureMessageIsNotLoggedOrPersisted(): void
    {
        $sensitiveDetails = 'recipient=user@example.test reset-token=raw-secret';
        $exception = new RuntimeException($sensitiveDetails);
        $message = new TestIdempotentMessage('operation-key');
        $key = $message::class . ':' . $message->idempotencyKey();

        $store = $this->createMock(IdempotencyStore::class);
        $store->expects(self::once())
            ->method('claim')
            ->with($key, $message::class)
            ->willReturn(new IdempotencyClaim('correlation-id', 'attempt-id', 1));
        $store->expects(self::once())
            ->method('fail')
            ->with($key, RuntimeException::class);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Messenger job processing failed.',
                self::callback(static function (array $context) use ($sensitiveDetails): bool {
                    $encoded = (string) json_encode($context);

                    return RuntimeException::class === ($context['exception_class'] ?? null)
                        && !array_key_exists('error', $context)
                        && !str_contains($encoded, $sensitiveDetails)
                        && !str_contains($encoded, 'user@example.test')
                        && !str_contains($encoded, 'raw-secret');
                }),
            );

        $next = $this->createMock(MiddlewareInterface::class);
        $next->expects(self::once())->method('handle')->willThrowException($exception);
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::once())->method('next')->willReturn($next);

        $middleware = new IdempotencyMiddleware($store, $logger);
        $envelope = (new Envelope($message))->with(new ReceivedStamp('async'));

        try {
            $middleware->handle($envelope, $stack);
            self::fail('The original exception must be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
            self::assertSame($sensitiveDetails, $caught->getMessage());
        }
    }

    public function testPersistenceFailureDoesNotReplaceOriginalJobFailure(): void
    {
        $message = new TestIdempotentMessage('operation-key');
        $exception = new RuntimeException('sensitive failure text');

        $store = $this->createMock(IdempotencyStore::class);
        $store->expects(self::once())->method('claim')->willReturn(new IdempotencyClaim('correlation-id', 'attempt-id', 1));
        $store->expects(self::once())->method('fail')->willThrowException(new RuntimeException('database detail with credentials'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('critical')
            ->with(
                'Messenger job failure state could not be persisted.',
                self::callback(
                    static fn(array $context): bool
                    => RuntimeException::class === ($context['exception_class'] ?? null)
                    && !str_contains((string) json_encode($context), 'database detail'),
                ),
            );
        $logger->expects(self::once())->method('error');

        $next = $this->createMock(MiddlewareInterface::class);
        $next->expects(self::once())->method('handle')->willThrowException($exception);
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::once())->method('next')->willReturn($next);

        try {
            (new IdempotencyMiddleware($store, $logger))->handle(
                (new Envelope($message))->with(new ReceivedStamp('async')),
                $stack,
            );
            self::fail('The original exception must be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }
}

final readonly class TestIdempotentMessage implements IdempotentMessage
{
    public function __construct(private string $key) {}

    public function idempotencyKey(): string
    {
        return $this->key;
    }
}
