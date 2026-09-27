<?php

declare(strict_types=1);

namespace App\Shared\Runtime;

use Symfony\Component\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsCommand(
    name: 'runtime:probe',
    description: 'Dispatches and waits for the asynchronous runtime probe.',
)]
final class RuntimeProbeCommand extends Command
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.async')]
        private readonly TransportInterface $asyncTransport,
        private readonly CacheInterface $cache,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('token', InputArgument::REQUIRED, 'Unique probe token.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $token = (string) $input->getArgument('token');
        $key = 'fartura.runtime_probe.' . $token;

        $this->asyncTransport->send(new Envelope(new RuntimeProbeMessage($token)));

        $deadline = microtime(true) + 20.0;
        do {
            $item = $this->cache->getItem($key);

            if ($item->isHit() && $item->get() === $token) {
                return Command::SUCCESS;
            }

            usleep(250_000);
        } while (microtime(true) < $deadline);

        $output->writeln('<error>Runtime probe was not processed by the worker.</error>');

        return Command::FAILURE;
    }
}
