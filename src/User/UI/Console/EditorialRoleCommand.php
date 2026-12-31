<?php

declare(strict_types=1);

namespace App\User\UI\Console;

use App\User\Application\Security\EditorialRoleChange;
use App\User\Application\Security\ManageEditorialRole;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:user:editorial-role', description: 'Previsualiza o confirma la concesión o retirada de ROLE_EDITOR.')]
final class EditorialRoleCommand extends Command
{
    public function __construct(private readonly ManageEditorialRole $roles)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'grant o revoke')
            ->addArgument('uuid', InputArgument::REQUIRED, 'UUID de la cuenta existente')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Repite el UUID para aplicar el cambio y revocar las sesiones.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        $id = $input->getArgument('uuid');
        $confirmation = $input->getOption('confirm');
        if (!in_array($action, ['grant', 'revoke'], true) || !is_string($id) || !Uuid::isValid($id)) {
            $output->writeln('<error>Indica grant o revoke y un UUID válido.</error>');

            return self::INVALID;
        }
        if (null !== $confirmation && $id !== $confirmation) {
            $output->writeln('<error>La confirmación debe coincidir con el UUID indicado.</error>');

            return self::INVALID;
        }

        $id = Uuid::fromString($id)->toRfc4122();
        $result = $this->roles->run($id, 'grant' === $action, null !== $confirmation);
        $output->writeln(sprintf('%s ROLE_EDITOR %s', $action, $id));
        $output->writeln(match ($result) {
            EditorialRoleChange::UnknownAccount => '<error>Cuenta inexistente.</error>',
            EditorialRoleChange::NotDesignated => '<error>El UUID no coincide con FARTURA_PUBLISHER_USER_ID.</error>',
            EditorialRoleChange::Inactive => '<error>Cuenta inactiva.</error>',
            EditorialRoleChange::Unverified => '<error>Correo sin verificar.</error>',
            EditorialRoleChange::Unchanged => 'Sin cambios. La cuenta ya tiene el estado solicitado.',
            EditorialRoleChange::Preview => 'Vista previa. Se modificará el rol y se revocarán las sesiones. Para aplicar, añade --confirm=' . $id,
            EditorialRoleChange::Applied => 'Rol actualizado y sesiones revocadas.',
        });

        return match ($result) {
            EditorialRoleChange::Preview, EditorialRoleChange::Unchanged, EditorialRoleChange::Applied => self::SUCCESS,
            default => self::FAILURE,
        };
    }
}
