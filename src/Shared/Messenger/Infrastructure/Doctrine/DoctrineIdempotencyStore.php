<?php

declare(strict_types=1);

namespace App\Shared\Messenger\Infrastructure\Doctrine;

use App\Shared\Messenger\IdempotencyClaim;
use App\Shared\Messenger\IdempotencyStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineIdempotencyStore implements IdempotencyStore
{
    private const LEASE_SECONDS = 3000;

    public function __construct(private Connection $connection) {}

    public function claim(string $key, string $messageClass): ?IdempotencyClaim
    {
        $now = new \DateTimeImmutable();
        $lockedUntil = $now->modify(sprintf('+%d seconds', self::LEASE_SECONDS));
        $correlationId = Uuid::v7()->toRfc4122();
        $attemptId = Uuid::v7()->toRfc4122();

        $inserted = $this->connection->executeStatement(
            <<<'SQL'
            INSERT INTO messenger_idempotency (
                idempotency_key,
                message_class,
                correlation_id,
                attempt_id,
                status,
                attempts,
                locked_until,
                created_at,
                updated_at
            ) VALUES (
                :idempotency_key,
                :message_class,
                :correlation_id,
                :attempt_id,
                'processing',
                1,
                :locked_until,
                :created_at,
                :updated_at
            )
            ON CONFLICT (idempotency_key) DO NOTHING
            SQL,
            [
                'idempotency_key' => $key,
                'message_class' => $messageClass,
                'correlation_id' => $correlationId,
                'attempt_id' => $attemptId,
                'locked_until' => $lockedUntil,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'locked_until' => Types::DATETIME_IMMUTABLE,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'updated_at' => Types::DATETIME_IMMUTABLE,
            ],
        );

        if (1 === $inserted) {
            return new IdempotencyClaim($correlationId, $attemptId, 1);
        }

        $row = $this->connection->fetchAssociative(
            'SELECT status, correlation_id, attempts, locked_until FROM messenger_idempotency WHERE idempotency_key = :idempotency_key',
            ['idempotency_key' => $key],
        );

        if (false === $row || 'completed' === $row['status']) {
            return null;
        }

        $currentLock = null;
        if (null !== $row['locked_until']) {
            $currentLock = new \DateTimeImmutable((string) $row['locked_until']);
        }

        if (
            'processing' === $row['status']
            && null !== $currentLock
            && $currentLock > $now
        ) {
            return null;
        }

        $attempt = ((int) $row['attempts']) + 1;
        $attemptId = Uuid::v7()->toRfc4122();

        $updated = $this->connection->executeStatement(
            <<<'SQL'
            UPDATE messenger_idempotency
               SET status = 'processing',
                   attempt_id = :attempt_id,
                   attempts = :attempts,
                   locked_until = :locked_until,
                   updated_at = :updated_at,
                   last_error = NULL
             WHERE idempotency_key = :idempotency_key
               AND status <> 'completed'
               AND (
                   status = 'failed'
                   OR locked_until IS NULL
                   OR locked_until <= :now
               )
            SQL,
            [
                'idempotency_key' => $key,
                'attempt_id' => $attemptId,
                'attempts' => $attempt,
                'locked_until' => $lockedUntil,
                'updated_at' => $now,
                'now' => $now,
            ],
            [
                'locked_until' => Types::DATETIME_IMMUTABLE,
                'updated_at' => Types::DATETIME_IMMUTABLE,
                'now' => Types::DATETIME_IMMUTABLE,
            ],
        );

        if (1 !== $updated) {
            return null;
        }

        return new IdempotencyClaim(
            (string) $row['correlation_id'],
            $attemptId,
            $attempt,
        );
    }

    public function complete(string $key): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
            UPDATE messenger_idempotency
               SET status = 'completed',
                   locked_until = NULL,
                   last_error = NULL,
                   updated_at = :updated_at
             WHERE idempotency_key = :idempotency_key
            SQL,
            [
                'idempotency_key' => $key,
                'updated_at' => new \DateTimeImmutable(),
            ],
            ['updated_at' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function fail(string $key, string $safeReason): void
    {
        // Only persist a safe exception class/category, never a free-form error message.
        $lastError = class_exists($safeReason) && is_a($safeReason, \Throwable::class, true)
            ? $safeReason
            : 'unknown_error';

        $this->connection->executeStatement(
            <<<'SQL'
            UPDATE messenger_idempotency
               SET status = 'failed',
                   locked_until = NULL,
                   last_error = :last_error,
                   updated_at = :updated_at
             WHERE idempotency_key = :idempotency_key
            SQL,
            [
                'idempotency_key' => $key,
                'last_error' => $lastError,
                'updated_at' => new \DateTimeImmutable(),
            ],
            ['updated_at' => Types::DATETIME_IMMUTABLE],
        );
    }
}
