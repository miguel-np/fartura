<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\Shared\Security\RecipePublisherPolicy;
use App\User\Application\Security\ManageEditorialRole;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\UI\Console\EditorialRoleCommand;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class EditorialRoleCommandTest extends KernelTestCase
{
    private EntityManagerInterface $manager;
    private TestHandler $audit;
    private string $id;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->audit = new TestHandler();
        $this->id = Uuid::v7()->toRfc4122();
    }

    private function command(string $designation): CommandTester
    {
        return new CommandTester(new EditorialRoleCommand(new ManageEditorialRole(
            $this->manager,
            new RecipePublisherPolicy($designation),
            new Logger('audit', [$this->audit]),
        )));
    }

    private function account(bool $active = true, bool $verified = true): UserRecord
    {
        $user = new UserRecord($this->id, $this->id . '@example.test', 'placeholder', ['ROLE_ADMIN'], $active, emailVerified: $verified);
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    public function testPreviewConfirmationIdempotenceAndRevocationAfterRotation(): void
    {
        $user = $this->account();
        $command = $this->command($this->id);
        $grant = ['action' => 'grant', 'uuid' => $this->id];
        $confirm = ['--confirm' => $this->id];
        self::assertSame(Command::SUCCESS, $command->execute($grant));
        self::assertStringContainsString('Vista previa', $command->getDisplay());
        self::assertSame(Command::INVALID, $command->execute($grant + ['--confirm' => Uuid::v7()->toRfc4122()]));
        $this->manager->refresh($user);
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], $user->getRoles());
        self::assertSame(1, $user->getSessionVersion());
        self::assertCount(0, $this->audit->getRecords());

        self::assertSame(Command::SUCCESS, $command->execute($grant + $confirm));
        self::assertSame(Command::SUCCESS, $command->execute($grant + $confirm));
        self::assertStringContainsString('Sin cambios', $command->getDisplay());
        $this->manager->refresh($user);
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_EDITOR'], $user->getRoles());
        self::assertSame(2, $user->getSessionVersion());

        $user->deactivate();
        $this->manager->flush();
        $command = $this->command(Uuid::v7()->toRfc4122());
        $revoke = ['action' => 'revoke', 'uuid' => $this->id];
        self::assertSame(Command::SUCCESS, $command->execute($revoke));
        self::assertTrue($user->hasEditorialRole());
        self::assertSame(Command::SUCCESS, $command->execute($revoke + $confirm));
        self::assertSame(Command::SUCCESS, $command->execute($revoke + $confirm));
        $this->manager->refresh($user);
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], $user->getRoles());
        self::assertSame(4, $user->getSessionVersion());
        self::assertCount(2, $this->audit->getRecords());
        foreach (['grant', 'revoke'] as $index => $action) {
            $record = $this->audit->getRecords()[$index];
            self::assertSame('security.editorial_role.changed', $record->message);
            self::assertSame(['user_id' => $this->id, 'action' => $action, 'source' => 'console'], $record->context);
        }
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function rejectedAccounts(): iterable
    {
        yield 'inactive' => [false, true, 'self'];
        yield 'unverified' => [true, false, 'self'];
        yield 'another publisher' => [true, true, Uuid::v7()->toRfc4122()];
        yield 'missing configuration' => [true, true, ''];
        yield 'invalid configuration' => [true, true, 'invalid'];
    }

    #[DataProvider('rejectedAccounts')]
    public function testGrantFailsClosed(bool $active, bool $verified, string $designation): void
    {
        $user = $this->account($active, $verified);
        $command = $this->command('self' === $designation ? $this->id : $designation);
        self::assertSame(Command::FAILURE, $command->execute(['action' => 'grant', 'uuid' => $this->id, '--confirm' => $this->id]));
        $this->manager->refresh($user);
        self::assertFalse($user->hasEditorialRole());
        self::assertSame(1, $user->getSessionVersion());
        self::assertCount(0, $this->audit->getRecords());
    }

    public function testRejectsEmailUnknownActionAndMissingAccount(): void
    {
        $command = $this->command($this->id);
        self::assertSame(Command::INVALID, $command->execute(['action' => 'grant', 'uuid' => 'user@example.test']));
        self::assertSame(Command::INVALID, $command->execute(['action' => 'admin', 'uuid' => $this->id]));
        self::assertSame(Command::FAILURE, $command->execute(['action' => 'grant', 'uuid' => $this->id, '--confirm' => $this->id]));
        self::assertCount(0, $this->audit->getRecords());
    }
}
