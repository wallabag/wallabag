<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\SiteConfig;

use PHPUnit\Framework\TestCase;
use Wallabag\SiteConfig\SiteConfig;

final class SiteConfigTest extends TestCase
{
    public function testInitSiteConfig(): void
    {
        $config = new SiteConfig([]);

        $this->assertSame([], $config->getExtraFields());
        $this->assertSame([], $config->getHttpHeaders());
    }

    public function testUnknownProperty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown property: "bad"');

        new SiteConfig([
            'bad' => true,
        ]);
    }

    public function testInitSiteConfigWillFullOptions(): void
    {
        $config = new SiteConfig([
            'host' => 'example.com',
            'requiresLogin' => true,
            'notLoggedInXpath' => '//all',
            'loginUri' => 'https://example.com/login',
            'usernameField' => 'username',
            'passwordField' => 'password',
            'extraFields' => [
                'action' => 'login',
                'foo' => 'bar',
            ],
            'username' => 'johndoe',
            'password' => 'unkn0wn',
            'httpHeaders' => [
                'user-agent' => 'Wallabag (Guzzle/5)',
            ],
        ]);

        $this->assertSame('example.com', $config->getHost());
        $this->assertTrue($config->requiresLogin());
        $this->assertSame([
            'action' => 'login',
            'foo' => 'bar',
        ], $config->getExtraFields());
        $this->assertSame([
            'user-agent' => 'Wallabag (Guzzle/5)',
        ], $config->getHttpHeaders());
    }
}
