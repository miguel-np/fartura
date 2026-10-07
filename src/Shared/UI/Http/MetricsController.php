<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Doctrine\DBAL\Connection;
use Redis;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MetricsController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Redis $redis,
        private readonly string $metricsToken,
    ) {}

    #[Route('/metrics', name: 'metrics', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $authorization = (string) $request->headers->get('Authorization', '');
        $prefix = 'Bearer ';
        if (
            '' === $this->metricsToken
            || !str_starts_with($authorization, $prefix)
            || !hash_equals($this->metricsToken, trim(substr($authorization, strlen($prefix))))
        ) {
            return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
        }

        $postgresUp = 0;
        $redisUp = 0;
        $asyncMessages = 0;
        $failedMessages = 0;
        $http5xx = 0;

        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
            $postgresUp = 1;

            $asyncMessages = (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'async'",
            );
            $failedMessages = (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'",
            );
        } catch (\Throwable) {
        }

        try {
            $this->redis->ping();
            $redisUp = 1;
            $http5xx = (int) ($this->redis->get('fartura:metrics:http:5xx') ?: 0);
        } catch (\Throwable) {
        }

        $body = implode("
", [
            '# HELP fartura_up Application metrics endpoint availability.',
            '# TYPE fartura_up gauge',
            'fartura_up 1',
            '# HELP fartura_postgres_up PostgreSQL dependency availability.',
            '# TYPE fartura_postgres_up gauge',
            sprintf('fartura_postgres_up %d', $postgresUp),
            '# HELP fartura_redis_up Redis dependency availability.',
            '# TYPE fartura_redis_up gauge',
            sprintf('fartura_redis_up %d', $redisUp),
            '# HELP fartura_messenger_async_messages Messages currently waiting in the async queue.',
            '# TYPE fartura_messenger_async_messages gauge',
            sprintf('fartura_messenger_async_messages %d', $asyncMessages),
            '# HELP fartura_messenger_failed_messages Messages currently in the failure queue.',
            '# TYPE fartura_messenger_failed_messages gauge',
            sprintf('fartura_messenger_failed_messages %d', $failedMessages),
            '# HELP fartura_http_responses_total Total HTTP responses by status class.',
            '# TYPE fartura_http_responses_total counter',
            sprintf('fartura_http_responses_total{status_class="5xx"} %d', $http5xx),
            '',
        ]);

        return new Response($body, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
