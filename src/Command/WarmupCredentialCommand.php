<?php

namespace Lle\CredentialBundle\Command;

use Lle\CredentialBundle\Service\WarmupCredentialService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'lle:credential:warmup',
    description: 'Update credentials list',
)]
class WarmupCredentialCommand extends AbstractRemoteCommand
{
    public function __construct(
        protected WarmupCredentialService $warmupCredentialService,
    ) {
        parent::__construct();
    }

    protected function process(OutputInterface $output): void
    {
        $this->warmupCredentialService->warmup();
        $output->writeln('<info>Credentials warmed up successfully.</info>');
    }
}
