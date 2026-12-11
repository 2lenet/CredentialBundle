<?php

namespace Lle\CredentialBundle\Command;

use Lle\CredentialBundle\Service\SyncGroupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'lle:credential:sync-groups',
    description: 'Sync local groups to the remote repository',
)]
class SyncGroupsCommand extends AbstractRemoteCommand
{
    public function __construct(
        protected SyncGroupService $syncGroupService,
    ) {
        parent::__construct();
    }

    protected function process(OutputInterface $output): void
    {
        $this->syncGroupService->sync();
        $output->writeln('<info>Groups synced successfully.</info>');
    }
}
