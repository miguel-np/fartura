<?php

declare(strict_types=1);

namespace App\Tests\Functional\Analytics;

use App\Tests\Support\FunctionalWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ProductAnalyticsControllerTest extends FunctionalWebTestCase
{
    public function testAcceptsAnAnonymousEventWithoutStoringPersonalData(): void
    {
        $client = static::createClient();

        $client->request(
            'POST',
            '/api/analytics/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode([
                'event' => 'search_no_results',
                'schema_version' => 1,
                'properties' => [
                    'surface' => 'search',
                    'locale' => 'es',
                    'result_count' => 0,
                ],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(202);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative(
            "SELECT event_name, actor_type, user_id, properties FROM product_analytics_event WHERE event_name = 'search_no_results' ORDER BY occurred_at DESC LIMIT 1",
        );

        self::assertNotFalse($row);
        self::assertSame('search_no_results', $row['event_name']);
        self::assertSame('anonymous', $row['actor_type']);
        self::assertNull($row['user_id']);
        $properties = json_decode((string) $row['properties'], true, 512, JSON_THROW_ON_ERROR);
        ksort($properties);
        self::assertSame(
            ['locale' => 'es', 'result_count' => 0, 'surface' => 'search'],
            $properties,
        );
    }

    public function testStoresAnonymousAuthorProfileOpenWithoutAuthorIdentity(): void
    {
        $client = static::createClient();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $before = (int) $connection->fetchOne("SELECT COUNT(*) FROM product_analytics_event WHERE event_name = 'author_profile_opened'");
        $client->request(
            'POST',
            '/api/analytics/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode([
                'event' => 'author_profile_opened',
                'schema_version' => 1,
                'properties' => ['locale' => 'es'],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(202);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame($before + 1, (int) $connection->fetchOne("SELECT COUNT(*) FROM product_analytics_event WHERE event_name = 'author_profile_opened'"));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM product_analytics_event WHERE event_name = 'author_profile_opened' AND (properties::jsonb - 'locale') <> '{}'::jsonb"));
    }

    public function testStoresRecipeClickFromAuthorProfile(): void
    {
        $client = static::createClient();
        $recipeId = Uuid::v7()->toRfc4122();

        $client->request(
            'POST',
            '/api/analytics/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode([
                'event' => 'author_recipe_clicked',
                'schema_version' => 1,
                'properties' => [
                    'recipe_id' => $recipeId,
                    'surface' => 'author_profile',
                    'locale' => 'es',
                    'rank' => 1,
                ],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(202);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame($recipeId, $connection->fetchOne(
            "SELECT properties ->> 'recipe_id' FROM product_analytics_event WHERE event_name = 'author_recipe_clicked' AND properties ->> 'recipe_id' = :id",
            ['id' => $recipeId],
        ));
    }

    public function testRejectsPersonalDataInEventProperties(): void
    {
        $client = static::createClient();

        $client->request(
            'POST',
            '/api/analytics/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode([
                'event' => 'search_started',
                'schema_version' => 1,
                'properties' => [
                    'surface' => 'search',
                    'locale' => 'es',
                    'email' => 'user@example.test',
                ],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(422);
    }
}
