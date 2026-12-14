<?php

namespace Lle\CredentialBundle\DependencyInjection;

use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('lle_credential');
        $rootNode = $treeBuilder->getRootNode();
        $rootNode
            ->children()
                ->scalarNode('client_url')
                    ->defaultNull()
                ->end()
                ->scalarNode('client_public_url')
                    ->defaultNull()
                ->end()
                ->scalarNode('project_code')
                    ->defaultNull()
                ->end()
                ->scalarNode('project_token')
                    ->defaultNull()
                ->end()
                ->arrayNode('protected_roles')
                    ->info('Roles only ROLE_SUPER_ADMIN may grant or revoke from the admin page (fnmatch patterns). Use [] to disable.')
                    ->defaultValue(['ROLE_ADMIN_DROITS', 'ROLE_CREDENTIAL_ACTION_*'])
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
