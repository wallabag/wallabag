<?php

namespace Tests\Wallabag\ImportBundle\Import;

use PHPUnit\Framework\TestCase;
use Wallabag\ImportBundle\Import\DeliciousImport;

class DeliciousImportTest extends TestCase
{
    use QueuedImportTrait;

    /**
     * @dataProvider markAsReadProvider
     */
    public function testQueuedMarkAsRead(bool $markAsRead): void
    {
        $states = $this->importThroughQueue(DeliciousImport::class, 'delicious_export.2021.02.06_21.10.json', $markAsRead);

        $this->assertNotEmpty($states);
        $this->assertNotContains(!$markAsRead, $states);
    }
}
