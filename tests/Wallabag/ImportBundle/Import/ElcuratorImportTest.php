<?php

namespace Tests\Wallabag\ImportBundle\Import;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Wallabag\CoreBundle\Entity\Entry;
use Wallabag\ImportBundle\Import\ElcuratorImport;

class ElcuratorImportTest extends TestCase
{
    use QueuedImportTrait;

    /**
     * @dataProvider markAsReadProvider
     */
    public function testQueuedMarkAsRead(bool $markAsRead): void
    {
        $states = $this->importThroughQueue(ElcuratorImport::class, 'elcurator.json', $markAsRead);

        $this->assertNotEmpty($states);
        $this->assertNotContains(!$markAsRead, $states);
    }

    /**
     * @dataProvider markAsReadProvider
     */
    public function testSynchronousMarkAsRead(bool $markAsRead): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->once())
            ->method('persist')
            ->with($this->callback(static fn (Entry $entry): bool => $markAsRead === (bool) $entry->isArchived()));

        $this->createImport(ElcuratorImport::class, $em)
            ->setMarkAsRead($markAsRead)
            ->setFilepath(__DIR__ . '/../fixtures/elcurator.json')
            ->import();
    }
}
