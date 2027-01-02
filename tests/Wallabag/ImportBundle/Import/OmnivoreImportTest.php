<?php

namespace Tests\Wallabag\ImportBundle\Import;

use PHPUnit\Framework\TestCase;
use Wallabag\ImportBundle\Import\OmnivoreImport;

class OmnivoreImportTest extends TestCase
{
    use QueuedImportTrait;

    /**
     * @dataProvider markAsReadProvider
     */
    public function testQueuedMarkAsRead(bool $markAsRead): void
    {
        $states = $this->importThroughQueue(OmnivoreImport::class, 'omnivore.json', $markAsRead);

        $entries = json_decode(file_get_contents(__DIR__ . '/../fixtures/omnivore.json'), true);
        $this->assertCount(\count($entries), $states);
        foreach ($entries as $entry) {
            $this->assertSame($markAsRead || 'Archived' === $entry['state'], $states[$entry['url']], $entry['url']);
        }
    }
}
