<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\SiteConfig;

use PHPUnit\Framework\TestCase;
use Wallabag\SiteConfig\ArraySiteConfigBuilder;
use Wallabag\SiteConfig\SiteConfig;

final class ArraySiteConfigBuilderTest extends TestCase
{
    public function testItReturnsSiteConfigThatExists(): void
    {
        $builder = new ArraySiteConfigBuilder([
            'example.com' => [],
        ]);
        $res = $builder->buildForHost('www.example.com');

        $this->assertInstanceOf(SiteConfig::class, $res);
    }

    public function testItReturnsFalseOnAHostThatDoesNotExist(): void
    {
        $builder = new ArraySiteConfigBuilder([
            'anotherexample.com' => [],
        ]);
        $res = $builder->buildForHost('example.com');

        $this->assertfalse($res);
    }
}
