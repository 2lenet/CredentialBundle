<?php

namespace Lle\CredentialBundle\Tests\DependencyInjection;

use Lle\CredentialBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

class ConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }

    public function testTheRolesGivingAccessToTheMatrixAreProtectedByDefault(): void
    {
        $this->assertSame(
            ['ROLE_ADMIN_DROITS', 'ROLE_CREDENTIAL_ACTION_*'],
            $this->process([])['protected_roles'],
        );
    }

    public function testTheListIsReplacedNotMerged(): void
    {
        $this->assertSame(['ROLE_X'], $this->process(['protected_roles' => ['ROLE_X']])['protected_roles']);
    }

    public function testTheProtectionCanBeDisabledWithAnEmptyList(): void
    {
        $this->assertSame([], $this->process(['protected_roles' => []])['protected_roles']);
    }

    public function testAnEmptyPatternIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['protected_roles' => ['']]);
    }
}
