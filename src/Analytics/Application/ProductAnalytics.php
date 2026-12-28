<?php

declare(strict_types=1);

namespace App\Analytics\Application;

use App\Analytics\Domain\ProductEventContract;
use App\Shared\Application\ProductEventRecorder;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\Uid\Uuid;

final class ProductAnalytics implements ProductEventRecorder
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $appSecret,
    ) {}

    /**
     * @param array<string, mixed> $properties
     */
    public function record(
        string $eventName,
        string $sessionId,
        ?string $userId,
        array $properties,
        ?\DateTimeImmutable $occurredAt = null,
        int $schemaVersion = ProductEventContract::SCHEMA_VERSION,
    ): void {
        $properties = ProductEventContract::normalize($eventName, $schemaVersion, $properties);

        if (null !== $userId && !Uuid::isValid($userId)) {
            throw new InvalidArgumentException('Product analytics user id must be a valid UUID.');
        }

        if ('' === $sessionId) {
            throw new InvalidArgumentException('Product analytics session id cannot be empty.');
        }

        try {
            $encodedProperties = json_encode($properties, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Product analytics properties could not be encoded.', previous: $exception);
        }

        $this->connection->insert('product_analytics_event', [
            'id' => Uuid::v7()->toRfc4122(),
            'event_name' => $eventName,
            'schema_version' => $schemaVersion,
            'actor_type' => null === $userId ? 'anonymous' : 'user',
            'user_id' => null === $userId ? null : strtolower($userId),
            'session_hash' => hash_hmac('sha256', $sessionId, $this->appSecret),
            'properties' => $encodedProperties,
            'occurred_at' => ($occurredAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }
}
