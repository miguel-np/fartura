<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\UI\Http\HealthController;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Redis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ReadinessDependencyFailureTest extends KernelTestCase
{
    public function testReadinessFailsClosedWhenDatabaseIsUnavailableWithoutDisclosingDetails(): void
    {
        self::bootKernel();
        $params = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->getParams();
        // Same isolated PostgreSQL server, a database that deliberately does not exist.
        $params['dbname'] = 'missing_readiness_' . bin2hex(random_bytes(6));
        unset($params['url']);
        $unavailable = DriverManager::getConnection($params);
        try {
            $response = (new HealthController($unavailable, new Redis(), new NullLogger()))->ready();
            self::assertSame(503, $response->getStatusCode());
            self::assertSame(['status' => 'unready', 'service' => 'fartura'], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $unavailable->close();
        }
    }

    public function testReadinessFailsClosedWhenRedisIsDisconnected(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        $response = (new HealthController($connection, new Redis(), new NullLogger()))->ready();
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'unready', 'service' => 'fartura'], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }
    public function testReadinessRejectsPositivePingOnAnUnconnectedClient(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        // A disconnected client may return a non-false ping result on different extension releases.
        $redis = new class extends Redis {
            public function isConnected(): bool
            {
                return false;
            }

            public function ping($message = null): Redis|bool|string
            {
                return true;
            }
        };
        $response = (new HealthController($connection, $redis, new NullLogger()))->ready();
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'unready', 'service' => 'fartura'], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

}
