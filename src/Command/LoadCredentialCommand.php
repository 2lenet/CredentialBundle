<?php

namespace Lle\CredentialBundle\Command;

use Lle\CredentialBundle\Service\LoadCredentialService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'lle:credential:load',
    description: 'Load credentials configuration',
)]
class LoadCredentialCommand extends AbstractRemoteCommand
{
    public function __construct(
        protected LoadCredentialService $loadCredentialService,
    ) {
        parent::__construct();
    }

    protected function process(OutputInterface $output): void
    {
        $this->loadCredentialService->load();
        $output->writeln('<info>Credentials loaded successfully.</info>');
    }

    protected function failsOnRemoteError(): bool
    {
        return true;
    }
}
