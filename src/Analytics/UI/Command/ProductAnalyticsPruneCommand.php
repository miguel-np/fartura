<?php

declare(strict_types=1);

namespace App\Analytics\UI\Command;

use App\Analytics\Application\ProductAnalyticsPruner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'product-analytics:prune',
    description: 'Delete product analytics events older than the retention window.',
)]
final class ProductAnalyticsPruneCommand extends Command
{
    public function __construct(
        private readonly ProductAnalyticsPruner $pruner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Retention in days.', '90');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = (int) $input->getOption('days');
        if ($days < 1 || $days > 3650) {
            $output->writeln('<error>--days must be between 1 and 3650.</error>');

            return Command::INVALID;
        }

        $before = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $days));
        $deleted = $this->pruner->prune($before);
        $output->writeln(sprintf('deleted=%d', $deleted));

        return Command::SUCCESS;
    }
}
