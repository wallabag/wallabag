<?php

namespace Wallabag\Tests\Functional;

class ReducedImportersKernel extends \AppKernel
{
    public function getCacheDir(): string
    {
        return \dirname(__DIR__, 2) . '/var/cache/test_reduced_importers';
    }
}
