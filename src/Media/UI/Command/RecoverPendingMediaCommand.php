<?php

declare(strict_types=1);

namespace App\Media\UI\Command;

use App\Media\Application\GenerateImageVariantsMessage;
use App\Media\Application\Port\MediaAssetRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

#[AsCommand(
    name: 'media:recover-pending',
    description: 'Reencola cargas de imagen pendientes cuyo último intento es antiguo.',
)]
final class RecoverPendingMediaCommand extends Command
{
    public function __construct(
        private readonly MediaAssetRepository $assets,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Antigüedad mínima en minutos.', '15')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Máximo de cargas por ejecución (1-500).', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $olderThan = filter_var($input->getOption('older-than'), FILTER_VALIDATE_INT);
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);

        if (false === $olderThan || $olderThan < 1 || $olderThan > 10080) {
            $output->writeln('<error>--older-than debe estar entre 1 y 10080 minutos.</error>');

            return Command::INVALID;
        }

        if (false === $limit || $limit < 1 || $limit > 500) {
            $output->writeln('<error>--limit debe estar entre 1 y 500.</error>');

            return Command::INVALID;
        }

        $cutoff = new \DateTimeImmutable(sprintf('-%d minutes', $olderThan));
        $ids = $this->assets->claimStalePendingIds($cutoff, $limit);
        $dispatched = 0;

        foreach ($ids as $id) {
            try {
                $this->bus->dispatch(new GenerateImageVariantsMessage($id));
                ++$dispatched;
            } catch (Throwable $exception) {
                $output->writeln(sprintf(
                    '<error>No se pudo reencolar la carga %s (error %s).</error>',
                    $id,
                    $exception::class,
                ));

                return Command::FAILURE;
            }
        }

        $output->writeln(sprintf('Reencoladas %d cargas pendientes de %d reclamadas.', $dispatched, count($ids)));

        return Command::SUCCESS;
    }
}
