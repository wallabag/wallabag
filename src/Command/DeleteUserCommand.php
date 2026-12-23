<?php

namespace Wallabag\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NoResultException;
use FOS\UserBundle\Model\UserManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Wallabag\Entity\User;
use Wallabag\Repository\UserRepository;

#[AsCommand(name: 'wallabag:user:delete', description: 'Delete a user with their entries, annotations, settings, site credentials, feed subscriptions and API clients')]
class DeleteUserCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserManagerInterface $userManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp('This command deletes a user with their entries, annotations, settings, site credentials, feed subscriptions and API clients. Tags and downloaded images are kept. It asks for confirmation, use the --force option to skip it. Deleting an admin also requires the --force-admin option')
            ->addArgument(
                'username',
                InputArgument::REQUIRED,
                'User to delete',
            )
            ->addOption(
                'force',
                null,
                InputOption::VALUE_NONE,
                'Delete the user without asking for confirmation',
            )
            ->addOption(
                'force-admin',
                null,
                InputOption::VALUE_NONE,
                'Allow deleting a user who is an admin',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $username = $input->getArgument('username');
        $force = (bool) $input->getOption('force');
        $forceAdmin = (bool) $input->getOption('force-admin');

        try {
            $user = $this->userRepository->findOneByUserName($username);
        } catch (NoResultException) {
            $io->error(\sprintf('User "%s" not found.', $username));

            return 1;
        }

        if (!$forceAdmin && $this->isAdmin($user)) {
            $io->error(\sprintf('User "%s" is an admin and can only be deleted with the --force-admin option.', $username));

            return 1;
        }

        if (!$force && !$input->isInteractive()) {
            $io->error(\sprintf('User "%s" has not been deleted. Use the --force option to delete a user without confirmation.', $username));

            return 1;
        }

        if (!$force && !$io->confirm(\sprintf('Are you sure you want to delete the user "%s" with their entries, annotations, settings, site credentials, feed subscriptions and API clients? This cannot be undone.', $username), false)) {
            $io->note('The user has not been deleted.');

            return 0;
        }

        // reload the roles, the user may have been promoted to admin while the confirmation was pending
        $this->entityManager->refresh($user);

        if (!$forceAdmin && $this->isAdmin($user)) {
            $io->error(\sprintf('User "%s" is now an admin and can only be deleted with the --force-admin option.', $username));

            return 1;
        }

        $this->userManager->deleteUser($user);

        $io->success(\sprintf('User "%s" deleted.', $username));

        return 0;
    }

    private function isAdmin(User $user): bool
    {
        return $user->hasRole('ROLE_SUPER_ADMIN') || $user->hasRole('ROLE_ADMIN');
    }
}
