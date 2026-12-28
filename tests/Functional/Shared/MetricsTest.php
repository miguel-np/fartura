<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Support\FunctionalWebTestCase;

final class MetricsTest extends FunctionalWebTestCase
{
    public function testMetricsAreNotPubliclyAccessible(): void
    {
        $client = static::createClient();
        $client->request('GET', '/metrics');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('', (string) $client->getResponse()->getContent());
    }

    public function testMetricsExposeOperationalGaugesWithBearerToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer ci-metrics-token']);

        self::assertResponseIsSuccessful();
        self::assertSame(
            'text/plain; version=0.0.4; charset=utf-8',
            $client->getResponse()->headers->get('Content-Type'),
        );

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString("fartura_up 1\n", $content);
        self::assertStringContainsString("fartura_postgres_up 1\n", $content);
        self::assertStringContainsString("fartura_redis_up 1\n", $content);
        self::assertStringContainsString("fartura_messenger_async_messages ", $content);
        self::assertStringContainsString("fartura_messenger_failed_messages ", $content);
        self::assertStringContainsString("fartura_messenger_queue_metrics_available 1\n", $content);
        self::assertStringContainsString("fartura_http_metrics_available 1\n", $content);
        self::assertStringContainsString('fartura_http_responses_total{status_class="2xx"} ', $content);
        self::assertStringContainsString('fartura_http_responses_total{status_class="5xx"} ', $content);
        self::assertStringNotContainsString('ci-metrics-token', $content);
        self::assertStringNotContainsString('ci-metrics-token', $content);
    }
}
