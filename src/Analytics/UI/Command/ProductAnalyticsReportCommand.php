<?php

declare(strict_types=1);

namespace App\Analytics\UI\Command;

use App\Analytics\Application\ProductAnalyticsReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'product-analytics:report',
    description: 'Show discovery funnel metrics from first-party product analytics.',
)]
final class ProductAnalyticsReportCommand extends Command
{
    public function __construct(
        private readonly ProductAnalyticsReport $report,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Number of days to include.', '7');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = (int) $input->getOption('days');
        if ($days < 1 || $days > 365) {
            $output->writeln('<error>--days must be between 1 and 365.</error>');

            return Command::INVALID;
        }

        $to = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $from = $to->modify(sprintf('-%d days', $days));
        $metrics = $this->report->summarize($from, $to);

        foreach ($metrics as $metric => $value) {
            $output->writeln(sprintf('%s=%s', $metric, is_float($value) ? number_format($value, 2, '.', '') : (string) $value));
        }

        return Command::SUCCESS;
    }
}
