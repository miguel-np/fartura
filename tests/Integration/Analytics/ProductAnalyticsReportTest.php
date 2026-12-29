<?php

declare(strict_types=1);

namespace App\Tests\Integration\Analytics;

use App\Analytics\Application\ProductAnalyticsReport;
use App\Analytics\UI\Command\ProductAnalyticsReportCommand;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class ProductAnalyticsReportTest extends KernelTestCase
{
    public function testReportRespectsHalfOpenIntervalDistinctSessionsAndSurfaceRates(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->beginTransaction();
        try {
            $events = [
                ['search_started', 'one', [], '2000-01-01 00:00:00'],
                ['search_started', 'one', [], '2000-01-01 00:01:00'],
                ['search_no_results', 'one', [], '2000-01-01 00:01:00'],
                ['recipe_impression', 'one', ['surface' => 'search'], '2000-01-01 00:01:00'],
                ['recipe_impression', 'two', ['surface' => 'search'], '2000-01-01 00:01:00'],
                ['recipe_impression', 'two', ['surface' => 'home'], '2000-01-01 00:01:00'],
                ['search_result_clicked', 'one', [], '2000-01-01 00:01:00'],
                ['homepage_recipe_clicked', 'two', [], '2000-01-01 00:01:00'],
                ['recipe_opened', 'one', [], '2000-01-01 00:01:00'],
                ['recipe_opened', 'two', [], '2000-01-01 00:01:00'],
                ['favorite_added', 'one', [], '2000-01-01 00:01:00'],
                ['author_profile_opened', 'one', [], '2000-01-01 00:01:00'],
                ['author_recipe_clicked', 'one', ['surface' => 'author_profile'], '2000-01-01 00:01:00'],
                ['author_recipe_clicked', 'two', ['surface' => 'related'], '2000-01-01 00:01:00'],
                ['search_started', 'outside', [], '1999-12-31 23:59:59'],
                ['recipe_opened', 'outside', [], '2000-01-02 00:00:00'],
            ];
            foreach ($events as [$event, $session, $properties, $when]) {
                $connection->insert('product_analytics_event', [
                    'id' => Uuid::v7()->toRfc4122(), 'event_name' => $event, 'schema_version' => 1,
                    'actor_type' => 'anonymous', 'user_id' => null, 'session_hash' => hash('sha256', $session),
                    'properties' => json_encode((object) $properties, JSON_THROW_ON_ERROR), 'occurred_at' => $when,
                ]);
            }
            $report = self::getContainer()->get(ProductAnalyticsReport::class);
            self::assertSame([
                'sessions' => 2, 'searches_started' => 2, 'searches_without_results' => 1, 'search_no_result_rate' => 50.0,
                'recipe_impressions' => 3, 'recipe_opens' => 2, 'recipe_open_rate' => 66.67,
                'search_recipe_impressions' => 2, 'search_result_clicks' => 1, 'search_ctr' => 50.0,
                'homepage_recipe_impressions' => 1, 'homepage_recipe_clicks' => 1, 'homepage_ctr' => 100.0,
                'favorites_added' => 1, 'save_rate' => 50.0, 'author_profile_opens' => 1, 'author_profile_recipe_clicks' => 1,
            ], $report->summarize(new DateTimeImmutable('2000-01-01'), new DateTimeImmutable('2000-01-02')));
            $empty = $report->summarize(new DateTimeImmutable('1990-01-01'), new DateTimeImmutable('1990-01-02'));
            self::assertSame(0, $empty['sessions']);
            self::assertSame(0.0, $empty['search_no_result_rate']);
            self::assertSame(0.0, $empty['recipe_open_rate']);
            self::assertSame(0.0, $empty['search_ctr']);
            self::assertSame(0.0, $empty['homepage_ctr']);
            self::assertSame(0.0, $empty['save_rate']);
        } finally {
            $connection->rollBack();
        }
    }

    public function testCommandRejectsInvalidPeriodAndFormatsZeroRatiosForEmptyData(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->beginTransaction();
        try {
            // A transaction-local table shadows the real fixture data only for this command.
            $connection->executeStatement('CREATE TEMP TABLE product_analytics_event (LIKE public.product_analytics_event INCLUDING DEFAULTS) ON COMMIT DROP');
            $tester = new CommandTester(new ProductAnalyticsReportCommand(self::getContainer()->get(ProductAnalyticsReport::class)));
            self::assertSame(Command::INVALID, $tester->execute(['--days' => '0']));
            self::assertSame(Command::INVALID, $tester->execute(['--days' => '366']));
            self::assertSame(Command::SUCCESS, $tester->execute(['--days' => '1']));
            self::assertStringContainsString("sessions=0\n", $tester->getDisplay());
            self::assertStringContainsString("search_ctr=0.00\n", $tester->getDisplay());
            self::assertStringContainsString("save_rate=0.00\n", $tester->getDisplay());
        } finally {
            $connection->rollBack();
        }
    }
}
