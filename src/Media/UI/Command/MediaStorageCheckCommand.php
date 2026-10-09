<?php

declare(strict_types=1);

namespace App\Media\UI\Command;

use App\Media\Application\Port\ObjectStorage;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'media:storage-check',
    description: 'Check private media storage write/read integrity and cleanup.',
)]
final class MediaStorageCheckCommand extends Command
{
    public function __construct(private readonly ObjectStorage $storage)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        unset($input);

        $key = sprintf('recipes/health-checks/fartura-%s.txt', bin2hex(random_bytes(16)));
        $expected = sprintf("Fartura storage check\n%s\n", bin2hex(random_bytes(24)));
        $failure = null;
        $cleanupFailed = false;

        try {
            $this->storage->putPrivate($key, $expected, 'text/plain');
            $actual = $this->storage->get($key);

            if (!hash_equals($expected, $actual)) {
                $failure = 'The object read-back did not match the written bytes.';
            }
        } catch (Throwable) {
            // Do not surface provider messages or credentials in CLI output.
            $failure = 'The storage write/read operation failed.';
        } finally {
            try {
                // Deleting a nonexistent key is harmless on S3-compatible storage.
                $this->storage->delete($key);
            } catch (Throwable) {
                $cleanupFailed = true;
            }
        }

        if (null !== $failure || $cleanupFailed) {
            $details = [];
            if (null !== $failure) {
                $details[] = $failure;
            }
            if ($cleanupFailed) {
                $details[] = sprintf('Temporary object cleanup failed; inspect key %s.', $key);
            }
            $output->writeln(sprintf('<error>Media storage check failed: %s</error>', implode(' ', $details)));

            return Command::FAILURE;
        }

        $output->writeln('Media storage check passed: private write/read integrity and cleanup.');

        return Command::SUCCESS;
    }
}
