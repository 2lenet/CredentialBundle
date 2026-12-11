<?php

namespace Lle\CredentialBundle\Tests\Functional;

use Lle\CredentialBundle\Service\RightsCache;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The console commands wired by the container, without any remote repository configured.
 */
class CommandsTest extends FunctionalTestCase
{
    private function executeConsoleCommand(string $name): CommandTester
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);
        $application = new Application($kernel);
        $tester = new CommandTester($application->find($name));
        $tester->execute([]);

        return $tester;
    }

    public function testWarmupWithoutRemoteConfigurationSucceedsAndResetsTheRightsCache(): void
    {
        /** @var CacheItemPoolInterface $pool */
        $pool = static::getContainer()->get('cache.app');
        $version = $pool->getItem(RightsCache::KEY_VERSION);
        $version->set('before');
        $pool->save($version);

        $tester = $this->executeConsoleCommand('lle:credential:warmup');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertNotSame('before', $pool->getItem(RightsCache::KEY_VERSION)->get());
    }

    public function testCommandsTalkingToTheRemoteAskForItsConfiguration(): void
    {
        foreach (['lle:credential:init-project', 'lle:credential:load', 'lle:credential:sync-groups'] as $name) {
            $tester = $this->executeConsoleCommand($name);

            self::assertSame(Command::FAILURE, $tester->getStatusCode(), $name);
            self::assertStringContainsString('You must define client configuration.', $tester->getDisplay(), $name);
        }
    }
}
