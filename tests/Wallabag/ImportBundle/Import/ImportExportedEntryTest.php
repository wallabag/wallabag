<?php

namespace Tests\Wallabag\ImportBundle\Import;

use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Tests\Wallabag\CoreBundle\WallabagCoreTestCase;
use Wallabag\CoreBundle\Entity\Entry;
use Wallabag\CoreBundle\Helper\ContentProxy;
use Wallabag\CoreBundle\Helper\EntriesExport;
use Wallabag\CoreBundle\Helper\TagsAssigner;
use Wallabag\CoreBundle\Repository\EntryRepository;
use Wallabag\ImportBundle\Import\WallabagImport;
use Wallabag\ImportBundle\Import\WallabagV1Import;
use Wallabag\ImportBundle\Import\WallabagV2Import;
use Wallabag\UserBundle\Entity\User;

class ImportExportedEntryTest extends WallabagCoreTestCase
{
    public function testExportedEntryKeepsItsDatesAuthorsAndOrigin()
    {
        $entry = new Entry($this->getEmptyUser());
        $entry->setUrl('http://0.0.0.0/exported-entry');
        $entry->setOriginUrl('http://0.0.0.0/origin');
        $entry->setTitle('Exported entry');
        $entry->setContent('<p>Content</p>');
        $entry->setMimetype('text/html');
        $entry->setCreatedAt(new \DateTime('2020-01-02 03:04:05'));
        $entry->setPublishedAt(new \DateTime('2019-01-02 03:04:05'));
        $entry->setPublishedBy(['First Author', 'Second Author']);
        $entry->setArchived(true);
        $entry->setArchivedAt(new \DateTime('2021-01-02 03:04:05'));
        $entry->setStarred(true);
        $entry->setStarredAt(new \DateTime('2022-01-02 03:04:05'));

        $importedEntry = $this->exportAndImport($entry);

        $this->assertSame('http://0.0.0.0/origin', $importedEntry->getOriginUrl());
        $this->assertSame(['First Author', 'Second Author'], $importedEntry->getPublishedBy());
        $this->assertSame('2020-01-02 03:04:05', $importedEntry->getCreatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2019-01-02 03:04:05', $importedEntry->getPublishedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2021-01-02 03:04:05', $importedEntry->getArchivedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2022-01-02 03:04:05', $importedEntry->getStarredAt()->format('Y-m-d H:i:s'));
    }

    public function testDatesWithAnotherTimezoneKeepTheirTime()
    {
        $json = (string) json_encode([[
            'title' => 'Another timezone',
            'url' => 'http://0.0.0.0/another-timezone',
            'content' => '<p>Content</p>',
            'mimetype' => 'text/html',
            'created_at' => '2020-07-02T10:00:00+05:30',
            'published_at' => '2019-07-02T10:00:00+05:30',
            'is_archived' => 1,
            'archived_at' => '2021-07-02T10:00:00+05:30',
            'is_starred' => 1,
            'starred_at' => '2022-07-02T10:00:00+05:30',
        ]]);

        $importedEntry = $this->import($this->getWallabagV2Import(), $json, 'http://0.0.0.0/another-timezone');

        $this->assertSame(strtotime('2020-07-02T10:00:00+05:30'), $importedEntry->getCreatedAt()->getTimestamp());
        $this->assertSame(strtotime('2019-07-02T10:00:00+05:30'), $importedEntry->getPublishedAt()->getTimestamp());
        $this->assertSame(strtotime('2021-07-02T10:00:00+05:30'), $importedEntry->getArchivedAt()->getTimestamp());
        $this->assertSame(strtotime('2022-07-02T10:00:00+05:30'), $importedEntry->getStarredAt()->getTimestamp());
    }

    public function testStarredEntryWithoutStarDateFromV1IsStarredAtImport()
    {
        $before = new \DateTime('-1 second');

        $import = new WallabagV1Import(
            $this->getEntityManager(),
            static::$container->get(ContentProxy::class),
            static::$container->get(TagsAssigner::class),
            new EventDispatcher(),
            new NullLogger(),
            'Untitled',
            'Content not fetched'
        );

        $importedEntry = $this->import($import, (string) json_encode([[
            'title' => 'Starred in v1',
            'url' => 'http://0.0.0.0/starred-in-v1',
            'content' => '<p>Content</p>',
            'is_read' => '0',
            'is_fav' => '1',
        ]]), 'http://0.0.0.0/starred-in-v1');

        $this->assertTrue($importedEntry->isStarred());
        $this->assertNotNull($importedEntry->getStarredAt());
        $this->assertGreaterThanOrEqual($before, $importedEntry->getStarredAt());
    }

    public function testInvalidOriginUrlAndDatesAreIgnored()
    {
        $before = new \DateTime('-1 second');

        $json = (string) json_encode([
            [
                'title' => 'Invalid values',
                'url' => 'http://0.0.0.0/invalid-values',
                'origin_url' => 'javascript:alert(1)',
                'content' => '<p>Content</p>',
                'mimetype' => 'text/html',
                'is_archived' => 1,
                'archived_at' => 'not a date',
                'is_starred' => 1,
                'starred_at' => 'not a date',
            ],
            [
                'title' => 'Next entry',
                'url' => 'http://0.0.0.0/next-entry',
                'content' => '<p>Content</p>',
                'mimetype' => 'text/html',
                'is_archived' => 0,
                'is_starred' => 0,
            ],
        ]);

        $importedEntry = $this->import($this->getWallabagV2Import(), $json, 'http://0.0.0.0/invalid-values');

        $this->assertNull($importedEntry->getOriginUrl());
        $this->assertGreaterThanOrEqual($before, $importedEntry->getArchivedAt());
        $this->assertGreaterThanOrEqual($before, $importedEntry->getStarredAt());
        $this->assertInstanceOf(Entry::class, static::$container->get(EntryRepository::class)->findByUrlAndUserId('http://0.0.0.0/next-entry', $this->getEmptyUser()->getId()));
    }

    private function exportAndImport(Entry $entry): Entry
    {
        $json = static::$container->get(EntriesExport::class)->setEntries([$entry])->exportJsonData();

        return $this->import($this->getWallabagV2Import(), $json, $entry->getUrl());
    }

    private function getWallabagV2Import(): WallabagV2Import
    {
        return new WallabagV2Import(
            $this->getEntityManager(),
            static::$container->get(ContentProxy::class),
            static::$container->get(TagsAssigner::class),
            new EventDispatcher(),
            new NullLogger()
        );
    }

    private function import(WallabagImport $import, string $content, string $url): Entry
    {
        $container = static::$container;
        $filepath = (string) tempnam(sys_get_temp_dir(), 'wallabag');
        file_put_contents($filepath, $content);

        $import->setUser($this->getEmptyUser());
        $import->setDisableContentUpdate(true);
        $import->setFilepath($filepath);

        try {
            $this->assertTrue($import->import());
        } finally {
            unlink($filepath);
        }

        $this->getEntityManager()->clear();

        $importedEntry = $container->get(EntryRepository::class)->findByUrlAndUserId($url, $this->getEmptyUser()->getId());
        \assert($importedEntry instanceof Entry);

        return $importedEntry;
    }

    private function getEmptyUser(): User
    {
        return $this->getEntityManager()->getRepository(User::class)->findOneByUserName('empty');
    }
}
