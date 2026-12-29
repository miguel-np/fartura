<?php

declare(strict_types=1);

namespace App\Tests\Integration\Privacy;

use App\Privacy\Application\Closure\AccountClosureCleanup;
use App\Privacy\UI\Command\PrivacyCleanupCommand;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class PrivacyRetentionCommandTest extends KernelTestCase
{
    public function testRetentionRemovesOnlyExpiredTokensAndOldResolvedReportsAndCanBeRepeated(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->beginTransaction();
        try {
            // Shadow only this connection's fixture tables. In particular no pending media or session tasks from other tests can run.
            foreach (['user_security_token', 'content_report', 'account_closure_cleanup'] as $table) {
                $connection->executeStatement(sprintf('CREATE TEMP TABLE %s (LIKE public.%s INCLUDING DEFAULTS) ON COMMIT DROP', $table, $table));
            }
            $user = Uuid::v7()->toRfc4122();
            $tokenRows = [
                ['expired-old', '-31 days', null, null],
                ['used-old', '+1 day', '-31 days', null],
                ['revoked-old', '+1 day', null, '-31 days'],
                ['expired-recent', '-29 days', null, null],
                ['active', '+1 day', null, null],
            ];
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $tokenIds = [];
            foreach ($tokenRows as [$name, $expires, $used, $revoked]) {
                $id = Uuid::v7()->toRfc4122();
                $tokenIds[$name] = $id;
                $connection->insert('user_security_token', ['id' => $id, 'user_id' => $user, 'token_type' => 'password_reset', 'token_hash' => hash('sha256', $id), 'expires_at' => $now->modify($expires)->format('Y-m-d H:i:s'), 'created_at' => $now->modify('-40 days')->format('Y-m-d H:i:s'), 'used_at' => null === $used ? null : $now->modify($used)->format('Y-m-d H:i:s'), 'revoked_at' => null === $revoked ? null : $now->modify($revoked)->format('Y-m-d H:i:s')]);
            }
            $reportIds = [];
            foreach ([['old-resolved', '-731 days', true], ['old-unresolved', '-731 days', false], ['recent-resolved', '-729 days', true]] as [$name, $age, $resolved]) {
                $id = Uuid::v7()->toRfc4122();
                $reportIds[$name] = $id;
                $connection->insert('content_report', ['id' => $id, 'reporter_id' => $user, 'target_type' => 'recipe', 'target_id' => Uuid::v7()->toRfc4122(), 'reason' => 'spam', 'status' => $resolved ? 'resolved' : 'reported', 'created_at' => $now->modify($age)->format('Y-m-d H:i:s'), 'resolved_at' => $resolved ? $now->modify('-1 day')->format('Y-m-d H:i:s') : null]);
            }
            $tester = new CommandTester(new PrivacyCleanupCommand($connection, self::getContainer()->get(AccountClosureCleanup::class)));
            self::assertSame(Command::SUCCESS, $tester->execute([]));
            self::assertStringContainsString('Removed 3 expired security tokens and 1 resolved reports past retention.', $tester->getDisplay());
            $remainingTokens = $connection->fetchFirstColumn('SELECT id::text FROM user_security_token ORDER BY id');
            self::assertEqualsCanonicalizing([$tokenIds['expired-recent'], $tokenIds['active']], $remainingTokens);
            self::assertEqualsCanonicalizing([$reportIds['old-unresolved'], $reportIds['recent-resolved']], $connection->fetchFirstColumn('SELECT id::text FROM content_report ORDER BY id'));
            self::assertSame(Command::SUCCESS, $tester->execute([]));
            self::assertStringContainsString('Removed 0 expired security tokens and 0 resolved reports past retention.', $tester->getDisplay());
        } finally {
            $connection->rollBack();
        }
    }
}
