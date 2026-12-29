<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review;

use App\Review\Application\ModerationService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class ModerationConcurrencyTest extends KernelTestCase
{
    public function testConcurrentRejectionCannotUndoAnotherResolvedReport(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $reporter = $this->user($manager);
        $otherReporter = $this->user($manager);
        $admin = $this->user($manager, ['ROLE_ADMIN']);
        $otherAdmin = $this->user($manager, ['ROLE_ADMIN']);
        $target = Uuid::v7()->toRfc4122();
        $connection->insert('recipe', ['id' => $target, 'author_id' => $reporter->id(), 'slug' => 'moderation-race-' . $target]);
        $moderation = self::getContainer()->get(ModerationService::class);
        $first = $moderation->createReport($reporter->id(), 'recipe', $target, 'spam')['id'];
        $second = $moderation->createReport($otherReporter->id(), 'recipe', $target, 'other')['id'];
        $name = 'moderation-race-' . bin2hex(random_bytes(5));
        $observer = DriverManager::getConnection($connection->getParams());
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Support/moderation-race-worker.php'], null, null, json_encode([
            'connection' => array_intersect_key($connection->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'serverVersion'])),
            'name' => $name, 'admin' => $otherAdmin->id(), 'report' => $second,
        ], JSON_THROW_ON_ERROR), 15);
        $connection->beginTransaction();
        try {
            // Keep the first resolved report uncommitted while another request rejects a different report.
            $moderation->resolveReport($admin->id(), $first, 'resolved');
            $process->start();
            $deadline = microtime(true) + 5.0;
            $blocked = false;
            do {
                $blocked = false !== $observer->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock'", ['name' => $name]);
                if ($blocked || !$process->isRunning()) {
                    break;
                }
                usleep(50_000);
            } while (microtime(true) < $deadline);
            self::assertTrue($blocked, 'The competing request must wait until the first decision is committed.');
            $connection->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertSame('resolved', $connection->fetchOne('SELECT status FROM content_report WHERE id = :id', ['id' => $first]));
            self::assertSame('rejected', $connection->fetchOne('SELECT status FROM content_report WHERE id = :id', ['id' => $second]));
            self::assertSame('hidden', $connection->fetchOne("SELECT visibility FROM content_moderation WHERE target_type = 'recipe' AND target_id = :target", ['target' => $target]));
            self::assertSame('spam', $connection->fetchOne("SELECT reason FROM content_moderation WHERE target_type = 'recipe' AND target_id = :target", ['target' => $target]));
            self::assertSame($admin->id(), $connection->fetchOne("SELECT moderated_by::text FROM content_moderation WHERE target_type = 'recipe' AND target_id = :target", ['target' => $target]));
            // Rejecting the final resolved report removes the global hiding decision.
            $moderation->resolveReport($otherAdmin->id(), $first, 'rejected');
            self::assertSame('visible', $connection->fetchOne("SELECT visibility FROM content_moderation WHERE target_type = 'recipe' AND target_id = :target", ['target' => $target]));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $process->stop(1);
            $observer->close();
            $connection->delete('content_moderation', ['target_type' => 'recipe', 'target_id' => $target]);
            $connection->delete('content_report', ['target_type' => 'recipe', 'target_id' => $target]);
            $connection->delete('recipe', ['id' => $target]);
        }
    }

    public function testReportDecisionRollsBackVisibilityIfReportUpdateFails(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $reporter = $this->user($manager);
        $admin = $this->user($manager, ['ROLE_ADMIN']);
        $target = Uuid::v7()->toRfc4122();
        $connection->insert('recipe', ['id' => $target, 'author_id' => $reporter->id(), 'slug' => 'moderation-rollback-' . $target]);
        $moderation = self::getContainer()->get(ModerationService::class);
        $report = $moderation->createReport($reporter->id(), 'recipe', $target, 'spam')['id'];
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_conflict_moderation_report() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic moderation rollback'; END; $$
            SQL);
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER test_conflict_moderation_report BEFORE UPDATE OF status ON content_report FOR EACH ROW WHEN (NEW.id = '%s'::uuid) EXECUTE FUNCTION test_conflict_moderation_report()",
            $report,
        ));
        try {
            try {
                $moderation->resolveReport($admin->id(), $report, 'resolved');
                self::fail('Synthetic report update must fail.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('synthetic moderation rollback', $exception->getMessage());
            }
            self::assertSame('reported', $connection->fetchOne('SELECT status FROM content_report WHERE id = :id', ['id' => $report]));
            self::assertFalse($connection->fetchOne("SELECT 1 FROM content_moderation WHERE target_type = 'recipe' AND target_id = :target", ['target' => $target]));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_conflict_moderation_report ON content_report');
            $connection->executeStatement('DROP FUNCTION test_conflict_moderation_report()');
            $connection->delete('content_report', ['id' => $report]);
            $connection->delete('recipe', ['id' => $target]);
        }
    }

    /** @param list<string> $roles */
    private function user(EntityManagerInterface $manager, array $roles = []): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'moderation-race-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder', $roles);
        $manager->persist($user);
        $manager->flush();

        return $user;
    }
}
