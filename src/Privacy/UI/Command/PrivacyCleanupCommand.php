<?php

declare(strict_types=1);

namespace App\Privacy\UI\Command;

use App\Privacy\Application\Closure\AccountClosureCleanup;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'privacy:cleanup',
    description: 'Remove temporary privacy-sensitive records past their retention period.',
)]
final class PrivacyCleanupCommand extends Command
{
    public function __construct(private readonly Connection $connection, private readonly AccountClosureCleanup $cleanup)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        unset($input);

        $tokens = $this->connection->executeStatement(
            "DELETE FROM user_security_token
             WHERE expires_at < CURRENT_TIMESTAMP - INTERVAL '30 days'
                OR used_at < CURRENT_TIMESTAMP - INTERVAL '30 days'
                OR revoked_at < CURRENT_TIMESTAMP - INTERVAL '30 days'",
        );

        $reports = $this->connection->executeStatement(
            "DELETE FROM content_report
             WHERE created_at < CURRENT_TIMESTAMP - INTERVAL '730 days'
               AND resolved_at IS NOT NULL",
        );

        $output->writeln(sprintf(
            'Removed %d expired security tokens and %d resolved reports past retention.',
            $tokens,
            $reports,
        ));

        $result = $this->cleanup->process(null, 100);
        $output->writeln(sprintf('Account closure cleanup: %d completed, %d failed and pending.', $result->completed, $result->failed));

        return $result->failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
