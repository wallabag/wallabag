<?php

declare(strict_types=1);

namespace Wallabag\Tests\Functional\Controller\Api;

class TaggingRuleRestControllerTest extends WallabagApiTestCase
{
    public function testExportEntry(): void
    {
        $this->client->request('GET', '/api/taggingrule/export');
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));
    }
}
