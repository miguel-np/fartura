<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateInterval;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class SecurityTokenConcurrencyTest extends KernelTestCase
{
    public function testConcurrentConsumersCanCommitOnlyOnePasswordReset(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'token-race-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic original credential');
        $owner->verifyEmail();
        $manager->persist($owner);
        $other = new UserRecord(Uuid::v7()->toRfc4122(), 'other-token-race-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic other credential');
        $other->verifyEmail();
        $manager->persist($other);
        $manager->flush();

        $initialVersion = $owner->getSessionVersion();
        $tokens = self::getContainer()->get(UserSecurityTokenService::class);
        $token = $tokens->issue($owner, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        $otherToken = $tokens->issue($other, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
        self::assertFalse($tokens->isUsable(UserSecurityTokenType::EmailVerification, $token));
        $name = 'token-race-' . bin2hex(random_bytes(5));
        $observer = DriverManager::getConnection($connection->getParams());
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Support/security-token-race-worker.php'], null, null, json_encode([
            'name' => $name, 'token' => $token,
        ], JSON_THROW_ON_ERROR), 15);

        $connection->beginTransaction();
        try {
            self::assertNotNull($tokens->consume(UserSecurityTokenType::PasswordReset, $token, static function (UserRecord $user): void {
                $user->changePasswordHash('synthetic accepted credential');
            }));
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
            self::assertTrue($blocked, 'A competing request must await the first account transaction.');
            $connection->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertSame("rejected\n", $process->getOutput());
            self::assertSame($initialVersion + 1, (int) $connection->fetchOne('SELECT session_version FROM app_user WHERE id = :id', ['id' => $owner->id()]));
            self::assertSame('synthetic accepted credential', $connection->fetchOne('SELECT password_hash FROM app_user WHERE id = :id', ['id' => $owner->id()]));
            self::assertFalse($tokens->isUsable(UserSecurityTokenType::PasswordReset, $token));
            self::assertTrue($tokens->isUsable(UserSecurityTokenType::PasswordReset, $otherToken));
            self::assertSame('synthetic other credential', $connection->fetchOne('SELECT password_hash FROM app_user WHERE id = :id', ['id' => $other->id()]));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $process->stop(1);
            $observer->close();
            $connection->delete('app_user', ['id' => $owner->id()]);
            $connection->delete('app_user', ['id' => $other->id()]);
        }
    }
}
