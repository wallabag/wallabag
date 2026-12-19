<?php

namespace Wallabag\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The listener is only useful for sessions stored in a database. With file sessions
 * it creates the session handler in CLI commands, which fails after the first output.
 */
class RemoveSessionSchemaListenerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->removeDefinition('doctrine.orm.listeners.pdo_session_handler_schema_listener');
    }
}
