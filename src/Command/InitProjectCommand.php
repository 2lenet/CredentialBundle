<?php

namespace Lle\CredentialBundle\Command;

use Lle\CredentialBundle\Exception\ProjectAlreadyInitializedException;
use Lle\CredentialBundle\Service\InitCredentialService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'lle:credential:init-project',
    description: 'Initialize a project',
)]
class InitProjectCommand extends AbstractRemoteCommand
{
    public function __construct(
        protected InitCredentialService $initCredentialService,
    ) {
        parent::__construct();
    }

    protected function process(OutputInterface $output): void
    {
        try {
            $this->initCredentialService->init();
            $output->writeln('<info>Project initialized successfully.</info>');
        } catch (ProjectAlreadyInitializedException $e) {
            $output->writeln('<comment>Project already initialized on remote: ' . $e->getMessage() . '</comment>');
        }
    }
}
