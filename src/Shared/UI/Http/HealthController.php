<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Redis;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Redis $redis,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/health/live', name: 'health_live', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok', 'service' => 'fartura']);
    }

    #[Route('/health/ready', name: 'health_ready', methods: ['GET'])]
    public function ready(): JsonResponse
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable $exception) {
            $this->logger->warning('readiness.dependency_check_failed', [
                'dependency' => 'postgresql',
                'exception_class' => $exception::class,
            ]);

            return new JsonResponse(['status' => 'unready', 'service' => 'fartura'], 503);
        }

        try {
            if (!$this->redis->isConnected() || !in_array($this->redis->ping(), [true, 'PONG', '+PONG'], true)) {
                throw new \RuntimeException('Redis ping failed.');
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('readiness.dependency_check_failed', [
                'dependency' => 'redis',
                'exception_class' => $exception::class,
            ]);

            return new JsonResponse(['status' => 'unready', 'service' => 'fartura'], 503);
        }

        return new JsonResponse(['status' => 'ready', 'service' => 'fartura']);
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function legacy(): JsonResponse
    {
        return $this->ready();
    }
}
