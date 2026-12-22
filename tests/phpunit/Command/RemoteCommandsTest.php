<?php

namespace Lle\CredentialBundle\Tests\Command;

use Lle\CredentialBundle\Command\InitProjectCommand;
use Lle\CredentialBundle\Command\LoadCredentialCommand;
use Lle\CredentialBundle\Command\SyncGroupsCommand;
use Lle\CredentialBundle\Command\WarmupCredentialCommand;
use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Exception\ProjectAlreadyInitializedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Service\InitCredentialService;
use Lle\CredentialBundle\Service\LoadCredentialService;
use Lle\CredentialBundle\Service\SyncGroupService;
use Lle\CredentialBundle\Service\WarmupCredentialService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class RemoteCommandsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}> command, service method, fails on remote error
     */
    public static function commands(): iterable
    {
        yield 'init' => [InitProjectCommand::class, 'init', false];
        yield 'load' => [LoadCredentialCommand::class, 'load', true];
        yield 'sync-groups' => [SyncGroupsCommand::class, 'sync', false];
        yield 'warmup' => [WarmupCredentialCommand::class, 'warmup', false];
    }

    private function makeCommand(string $class, string $method, ?\Throwable $failure): Command
    {
        $serviceClass = match ($class) {
            InitProjectCommand::class => InitCredentialService::class,
            LoadCredentialCommand::class => LoadCredentialService::class,
            SyncGroupsCommand::class => SyncGroupService::class,
            default => WarmupCredentialService::class,
        };
        $service = $this->createMock($serviceClass);
        $invocation = $service->expects($this->once())->method($method);
        if ($failure) {
            $invocation->willThrowException($failure);
        }

        $command = new $class($service);
        self::assertInstanceOf(Command::class, $command);

        return $command;
    }

    #[DataProvider('commands')]
    public function testSuccess(string $class, string $method): void
    {
        $tester = new CommandTester($this->makeCommand($class, $method, null));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('successfully', $tester->getDisplay());
    }

    #[DataProvider('commands')]
    public function testMissingConfigurationAlwaysFails(string $class, string $method): void
    {
        foreach (
            [
                new ConfigurationClientUrlNotDefinedException(),
                new ConfigurationProjectCodeNotDefinedException(),
                new ConfigurationProjectTokenNotDefinedException(),
            ] as $failure
        ) {
            $tester = new CommandTester($this->makeCommand($class, $method, $failure));

            $this->assertSame(Command::FAILURE, $tester->execute([]));
            $this->assertStringContainsString('You must define client configuration.', $tester->getDisplay());
        }
    }

    #[DataProvider('commands')]
    public function testRemoteErrorFailsOnlyWhereItMust(string $class, string $method, bool $fails): void
    {
        $tester = new CommandTester($this->makeCommand($class, $method, new RemoteApiException('boom')));

        $this->assertSame($fails ? Command::FAILURE : Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('boom', $tester->getDisplay());
    }

    public function testInitReportsAnAlreadyInitializedProjectAsAWarning(): void
    {
        $command = $this->makeCommand(
            InitProjectCommand::class,
            'init',
            new ProjectAlreadyInitializedException('exists'),
        );
        $tester = new CommandTester($command);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('already initialized', $tester->getDisplay());
    }
}
