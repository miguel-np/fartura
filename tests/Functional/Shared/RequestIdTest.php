<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Support\FunctionalWebTestCase;

final class RequestIdTest extends FunctionalWebTestCase
{
    public function testRequestIdIsGeneratedByServerAndReturnedForSupport(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health/live', server: ['HTTP_X_REQUEST_ID' => 'client-controlled-id']);

        self::assertResponseIsSuccessful();
        $firstId = $client->getResponse()->headers->get('X-Request-Id');
        self::assertIsString($firstId);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', $firstId);
        self::assertNotSame('client-controlled-id', $firstId);

        $client->request('GET', '/health/live');
        $secondId = $client->getResponse()->headers->get('X-Request-Id');

        self::assertIsString($secondId);
        self::assertNotSame($firstId, $secondId);
    }
}
