<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\Port\ObjectStorage;
use App\Media\UI\Command\MediaStorageCheckCommand;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MediaStorageCheckCommandTest extends \PHPUnit\Framework\TestCase
{
    public function testRoundTripAndCleanupSucceed(): void
    {
        $storage = new InMemoryStorageForCheck();
        $tester = new CommandTester(new MediaStorageCheckCommand($storage));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('integrity and cleanup', $tester->getDisplay());
        self::assertSame([], $storage->objects);
    }

    public function testReadBackMismatchFailsAndStillAttemptsCleanup(): void
    {
        $storage = new InMemoryStorageForCheck();
        $storage->corruptRead = true;
        $tester = new CommandTester(new MediaStorageCheckCommand($storage));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('did not match', $tester->getDisplay());
        self::assertSame([], $storage->objects);
    }

    public function testCleanupFailureFailsWithoutPrintingObjectContents(): void
    {
        $storage = new InMemoryStorageForCheck();
        $storage->failDelete = true;
        $tester = new CommandTester(new MediaStorageCheckCommand($storage));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('cleanup failed', $tester->getDisplay());
        self::assertStringNotContainsString('Fartura storage check', $tester->getDisplay());
    }
}

final class InMemoryStorageForCheck implements ObjectStorage
{
    /** @var array<string,string> */
    public array $objects = [];

    public bool $corruptRead = false;

    public bool $failDelete = false;

    public function putPrivate(string $path, string $contents, string $contentType): void
    {
        unset($contentType);
        $this->objects[$path] = $contents;
    }

    public function get(string $path): string
    {
        if (!array_key_exists($path, $this->objects)) {
            throw new RuntimeException('Object not found.');
        }

        return $this->corruptRead ? $this->objects[$path] . 'corrupt' : $this->objects[$path];
    }

    public function delete(string $path): void
    {
        if ($this->failDelete) {
            throw new RuntimeException('Delete denied.');
        }
        unset($this->objects[$path]);
    }
}
