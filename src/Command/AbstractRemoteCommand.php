<?php

namespace Lle\CredentialBundle\Command;

use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Common error handling of the commands talking to the remote repository: a missing client
 * configuration always fails, a remote error is a warning unless the command says otherwise.
 */
abstract class AbstractRemoteCommand extends Command
{
    /**
     * Runs the command and prints its success message.
     *
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    abstract protected function process(OutputInterface $output): void;

    /**
     * A command that must not report success when the remote call failed returns true.
     */
    protected function failsOnRemoteError(): bool
    {
        return false;
    }

    protected function remoteErrorMessage(RemoteApiException $e): string
    {
        return $this->failsOnRemoteError()
            ? '<error>Remote error: ' . $e->getMessage() . '</error>'
            : '<comment>Remote sync failed: ' . $e->getMessage() . '</comment>';
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->process($output);
        } catch (ConfigurationProjectCodeNotDefinedException | ConfigurationClientUrlNotDefinedException | ConfigurationProjectTokenNotDefinedException) {
            $output->writeln('<error>You must define client configuration.</error>');

            return Command::FAILURE;
        } catch (RemoteApiException $e) {
            $output->writeln($this->remoteErrorMessage($e));

            return $this->failsOnRemoteError() ? Command::FAILURE : Command::SUCCESS;
        }

        return Command::SUCCESS;
    }
}
