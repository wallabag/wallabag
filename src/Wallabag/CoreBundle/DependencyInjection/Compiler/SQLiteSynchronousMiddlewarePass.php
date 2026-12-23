<?php

namespace Wallabag\CoreBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Wallabag\CoreBundle\Doctrine\SQLiteSynchronousMiddleware;

/**
 * DoctrineBundle < 2.10 can't order middlewares by priority, so prepend ours to each connection
 * to wrap the native driver.
 */
class SQLiteSynchronousMiddlewarePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container)
    {
        foreach (array_keys($container->getParameter('doctrine.connections')) as $name) {
            $configuration = $container->getDefinition('doctrine.dbal.' . $name . '_connection.configuration');
            $methodCalls = $configuration->getMethodCalls();

            foreach ($methodCalls as &$methodCall) {
                if ('setMiddlewares' === $methodCall[0]) {
                    array_unshift($methodCall[1][0], new Reference(SQLiteSynchronousMiddleware::class));
                }
            }
            unset($methodCall);

            $configuration->setMethodCalls($methodCalls);
        }
    }
}
