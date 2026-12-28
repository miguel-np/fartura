<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Support\FunctionalWebTestCase;

final class HealthTest extends FunctionalWebTestCase
{
    public function testLivenessDoesNotRequireDependencies(): void
    {
        $client = static::createClient();

        $client->request('GET', '/health/live');

        self::assertResponseIsSuccessful();
        self::assertJson($client->getResponse()->getContent());
        self::assertStringContainsString('"status":"ok"', $client->getResponse()->getContent());
    }

    public function testReadinessChecksApplicationDependencies(): void
    {
        $client = static::createClient();

        $client->request('GET', '/health/ready');

        self::assertResponseIsSuccessful();
        self::assertJson($client->getResponse()->getContent());
        self::assertStringContainsString('"status":"ready"', $client->getResponse()->getContent());
    }

    public function testLegacyHealthEndpointRemainsCompatible(): void
    {
        $client = static::createClient();

        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"status":"ready"', $client->getResponse()->getContent());
    }
}
