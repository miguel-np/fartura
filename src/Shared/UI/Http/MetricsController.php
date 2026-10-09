<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Redis;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MetricsController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Redis $redis,
        private readonly string $metricsToken,
        private readonly LoggerInterface $logger,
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
        $queueMetricsAvailable = 0;
        $httpMetricsAvailable = 0;
        $asyncMessages = null;
        $failedMessages = null;
        $httpResponses = [];

        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
            $postgresUp = 1;
        } catch (\Throwable $exception) {
            $this->logger->warning('metrics.dependency_check_failed', [
                'dependency' => 'postgresql',
                'exception_class' => $exception::class,
            ]);
        }

        if (1 === $postgresUp) {
            try {
                $asyncMessages = (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'async'",
                );
                $failedMessages = (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'",
                );
                $queueMetricsAvailable = 1;
            } catch (\Throwable $exception) {
                $this->logger->warning('metrics.query_failed', [
                    'dependency' => 'messenger_queue',
                    'exception_class' => $exception::class,
                ]);
            }
        }

        try {
            if (false === $this->redis->ping()) {
                throw new \RuntimeException('Redis ping failed.');
            }

            $redisUp = 1;
            for ($statusClass = 1; $statusClass <= 5; ++$statusClass) {
                $key = sprintf('fartura:metrics:http:%dxx', $statusClass);
                $httpResponses[$statusClass] = (int) ($this->redis->get($key) ?: 0);
            }
            $httpMetricsAvailable = 1;
        } catch (\Throwable $exception) {
            $this->logger->warning('metrics.dependency_check_failed', [
                'dependency' => 'redis',
                'exception_class' => $exception::class,
            ]);
        }

        $lines = [
            '# HELP fartura_up Application metrics endpoint availability.',
            '# TYPE fartura_up gauge',
            'fartura_up 1',
            '# HELP fartura_postgres_up PostgreSQL dependency availability.',
            '# TYPE fartura_postgres_up gauge',
            sprintf('fartura_postgres_up %d', $postgresUp),
            '# HELP fartura_redis_up Redis dependency availability.',
            '# TYPE fartura_redis_up gauge',
            sprintf('fartura_redis_up %d', $redisUp),
            '# HELP fartura_messenger_queue_metrics_available Whether Messenger queue depths could be queried.',
            '# TYPE fartura_messenger_queue_metrics_available gauge',
            sprintf('fartura_messenger_queue_metrics_available %d', $queueMetricsAvailable),
            '# HELP fartura_http_metrics_available Whether HTTP response counters could be queried from Redis.',
            '# TYPE fartura_http_metrics_available gauge',
            sprintf('fartura_http_metrics_available %d', $httpMetricsAvailable),
        ];

        if (1 === $queueMetricsAvailable) {
            $lines[] = '# HELP fartura_messenger_async_messages Messages currently waiting in the async queue.';
            $lines[] = '# TYPE fartura_messenger_async_messages gauge';
            $lines[] = sprintf('fartura_messenger_async_messages %d', $asyncMessages);
            $lines[] = '# HELP fartura_messenger_failed_messages Messages currently in the failure queue.';
            $lines[] = '# TYPE fartura_messenger_failed_messages gauge';
            $lines[] = sprintf('fartura_messenger_failed_messages %d', $failedMessages);
        }

        if (1 === $httpMetricsAvailable) {
            $lines[] = '# HELP fartura_http_responses_total Total HTTP responses by status class.';
            $lines[] = '# TYPE fartura_http_responses_total counter';
            foreach ($httpResponses as $statusClass => $count) {
                $lines[] = sprintf('fartura_http_responses_total{status_class="%dxx"} %d', $statusClass, $count);
            }
        }

        return new Response(implode("\n", [...$lines, '']), Response::HTTP_OK, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
