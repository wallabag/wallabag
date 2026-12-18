<?php

namespace Wallabag\Tests\Fixtures;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class AccountEmailTestKernel extends \AppKernel
{
    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/account-email';
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        // The FOSUserBundle translations insert the links into the email body.
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'translator' => [
                    'enabled' => true,
                ],
            ]);
        });
    }
}
