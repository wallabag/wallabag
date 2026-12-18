<?php

namespace Wallabag\Tests\Unit\Helper;

use Craue\ConfigBundle\Util\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wallabag\Helper\WebArchive;

final class WebArchiveTest extends TestCase
{
    public function testDisabledDoesNotCallTheWaybackMachine(): void
    {
        $client = new MockHttpClient();

        $this->assertNull($this->getWebArchive($client, false)->findSnapshot('https://example.com/a'));
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function testSnapshotFound(): void
    {
        $response = new MockResponse(json_encode(['archived_snapshots' => ['closest' => [
            'status' => '200',
            'url' => 'http://web.archive.org/web/2020/https://example.com/a?b=1&c=2',
        ]]]));

        $snapshot = $this->getWebArchive(new MockHttpClient($response))->findSnapshot('https://example.com/a?b=1&c=2');

        $this->assertSame('https://web.archive.org/web/2020/https://example.com/a?b=1&c=2', $snapshot);
        $this->assertStringContainsString('%26c%3D2', $response->getRequestUrl());
    }

    private function getWebArchive(MockHttpClient $client, bool $enabled = true): WebArchive
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn($enabled ? '1' : '0');

        return new WebArchive($client, $config, new NullLogger());
    }
}
