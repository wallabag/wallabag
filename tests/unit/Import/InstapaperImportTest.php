<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Import;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\UnitOfWork;
use M6Web\Component\RedisMock\RedisMockFactory;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Simpleue\Queue\RedisQueue;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Helper\ContentProxy;
use Wallabag\Helper\TagsAssigner;
use Wallabag\Import\InstapaperImport;
use Wallabag\Redis\Producer;
use Wallabag\Repository\EntryRepository;

final class InstapaperImportTest extends TestCase
{
    protected $user;

    protected $em;

    protected $logHandler;

    protected $contentProxy;

    protected $tagsAssigner;

    protected $uow;

    public function testInit(): void
    {
        $instapaperImport = $this->getInstapaperImport();

        $this->assertSame('Instapaper', $instapaperImport->getName());
        $this->assertNotEmpty($instapaperImport->getUrl());
        $this->assertSame('import.instapaper.description', $instapaperImport->getDescription());
    }

    public function testImport(): void
    {
        $instapaperImport = $this->getInstapaperImport(false, 4);
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/instapaper-export.csv');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(4))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(4))
            ->method('updateEntry');

        // Verify that assignTagsToEntry is called once for the entry with a folder tag
        // (the other 3 entries have status folders: Unread, Archive, Starred which shouldn't become tags)
        $this->tagsAssigner
            ->expects($this->once())
            ->method('assignTagsToEntry')
            ->with($this->anything(), ['test_tag'], []);

        $res = $instapaperImport->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 4,
            'queued' => 0,
        ], $instapaperImport->getSummary());
    }

    public function testImportNewFormat(): void
    {
        $instapaperImport = $this->getInstapaperImport(false, 4);
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/instapaper-export-new.csv');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(4))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(4))
            ->method('updateEntry');

        // Entries are imported in reverse order and the first one has no tags
        $assignedTags = [];
        $this->tagsAssigner
            ->expects($this->exactly(3))
            ->method('assignTagsToEntry')
            ->willReturnCallback(static function ($entry, $tags) use (&$assignedTags): array {
                $assignedTags[] = $tags;

                return [];
            });

        $createdAt = [];
        $this->em
            ->expects($this->exactly(4))
            ->method('persist')
            ->willReturnCallback(static function (Entry $entry) use (&$createdAt): void {
                /** @var \DateTimeInterface|null $entryCreatedAt */
                $entryCreatedAt = $entry->getCreatedAt();
                $createdAt[] = $entryCreatedAt?->getTimestamp();
            });

        $res = $instapaperImport->import();

        $this->assertTrue($res);
        $this->assertSame([['test_tag', 'politics', 'twitter', 'news'], ['social'], ['react', 'javascript']], $assignedTags);
        $this->assertSame([1700000003, 1700000002, 1700000001, null], $createdAt);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 4,
            'queued' => 0,
        ], $instapaperImport->getSummary());
    }

    public function testImportAndMarkAllAsRead(): void
    {
        $instapaperImport = $this->getInstapaperImport(false, 1);
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/instapaper-export.csv');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(4))
            ->method('findByUrlAndUserId')
            ->willReturnOnConsecutiveCalls(false, true, true, true);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->once())
            ->method('updateEntry');

        // check that every entry persisted are archived
        $this->em
            ->expects($this->once())
            ->method('persist')
            ->with($this->callback(static function ($persistedEntry): bool {
                self::assertTrue((bool) $persistedEntry->isArchived());

                return true;
            }));

        $res = $instapaperImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);

        $this->assertSame([
            'skipped' => 3,
            'imported' => 1,
            'queued' => 0,
        ], $instapaperImport->getSummary());
    }

    public function testImportWithRabbit(): void
    {
        $instapaperImport = $this->getInstapaperImport();
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/instapaper-export.csv');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->never())
            ->method('findByUrlAndUserId');

        $this->em
            ->expects($this->never())
            ->method('getRepository');

        $this->contentProxy
            ->expects($this->never())
            ->method('updateEntry');

        $producer = $this->createMock(\OldSound\RabbitMqBundle\RabbitMq\Producer::class);

        $producer
            ->expects($this->exactly(4))
            ->method('publish');

        $instapaperImport->setProducer($producer);

        $res = $instapaperImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 4,
        ], $instapaperImport->getSummary());
    }

    public function testImportWithRedis(): void
    {
        $instapaperImport = $this->getInstapaperImport();
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/instapaper-export.csv');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->never())
            ->method('findByUrlAndUserId');

        $this->em
            ->expects($this->never())
            ->method('getRepository');

        $this->contentProxy
            ->expects($this->never())
            ->method('updateEntry');

        $factory = new RedisMockFactory();
        $redisMock = $factory->getAdapter(Client::class, true);

        $queue = new RedisQueue($redisMock, 'instapaper');
        $producer = new Producer($queue);

        $instapaperImport->setProducer($producer);

        $res = $instapaperImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 4,
        ], $instapaperImport->getSummary());

        $this->assertNotEmpty($redisMock->lpop('instapaper'));
    }

    public function testImportBadFile(): void
    {
        $instapaperImport = $this->getInstapaperImport();
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/wallabag-v1.jsonx');

        $res = $instapaperImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('InstapaperImport: unable to read file', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    public function testImportUserNotDefined(): void
    {
        $instapaperImport = $this->getInstapaperImport(true);
        $instapaperImport->setFilepath(__DIR__ . '/../../fixtures/Import/instapaper-export.csv');

        $res = $instapaperImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('InstapaperImport: user is not defined', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    private function getInstapaperImport(bool $unsetUser = false, int $dispatched = 0): InstapaperImport
    {
        $this->user = new User();

        $this->em = $this->createMock(EntityManager::class);

        $this->uow = $this->createMock(UnitOfWork::class);

        $this->em
            ->method('getUnitOfWork')
            ->willReturn($this->uow);

        $this->uow
            ->method('getScheduledEntityInsertions')
            ->willReturn([]);

        $this->contentProxy = $this->createMock(ContentProxy::class);

        $this->tagsAssigner = $this->createMock(TagsAssigner::class);

        $dispatcher = $this->createMock(EventDispatcher::class);

        $dispatcher
            ->expects($this->exactly($dispatched))
            ->method('dispatch');

        $this->logHandler = new TestHandler();
        $logger = new Logger('test', [$this->logHandler]);

        $import = new InstapaperImport($this->em, $this->contentProxy, $this->tagsAssigner, $dispatcher, $logger);

        if (false === $unsetUser) {
            $import->setUser($this->user);
        }

        return $import;
    }
}
