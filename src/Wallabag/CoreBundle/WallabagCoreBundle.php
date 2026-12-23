<?php

namespace Wallabag\CoreBundle;

use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Wallabag\CoreBundle\DependencyInjection\Compiler\SQLiteSynchronousMiddlewarePass;

class WallabagCoreBundle extends Bundle
{
    public function build(ContainerBuilder $container)
    {
        parent::build($container);

        // After DoctrineBundle's MiddlewaresPass (0) and DAMA's test pass (-1), which opens a
        // transaction around the connection: SQLite can't change `synchronous` inside one.
        $container->addCompilerPass(new SQLiteSynchronousMiddlewarePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -2);
    }
}
