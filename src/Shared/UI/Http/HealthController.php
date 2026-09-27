<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Doctrine\DBAL\Connection;
use Redis;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Redis $redis,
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
            $this->redis->ping();
        } catch (\Throwable) {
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
