<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Import;

use Doctrine\ORM\EntityManager;
use M6Web\Component\RedisMock\RedisMockFactory;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Simpleue\Queue\RedisQueue;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Wallabag\Entity\User;
use Wallabag\Helper\ContentProxy;
use Wallabag\Helper\TagsAssigner;
use Wallabag\Import\FirefoxImport;
use Wallabag\Redis\Producer;
use Wallabag\Repository\EntryRepository;

final class FirefoxImportTest extends TestCase
{
    protected $user;

    protected $em;

    protected $logHandler;

    protected $contentProxy;

    protected $tagsAssigner;

    public function testInit(): void
    {
        $firefoxImport = $this->getFirefoxImport();

        $this->assertSame('Firefox', $firefoxImport->getName());
        $this->assertNotEmpty($firefoxImport->getUrl());
        $this->assertSame('import.firefox.description', $firefoxImport->getDescription());
    }

    public function testImport(): void
    {
        $firefoxImport = $this->getFirefoxImport(false, 2);
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(2))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(2))
            ->method('updateEntry');

        $res = $firefoxImport->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 2,
            'queued' => 0,
        ], $firefoxImport->getSummary());
    }

    public function testImportAndMarkAllAsRead(): void
    {
        $firefoxImport = $this->getFirefoxImport(false, 1);
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(2))
            ->method('findByUrlAndUserId')
            ->willReturnOnConsecutiveCalls(false, true);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(1))
            ->method('updateEntry');

        // check that every entry persisted are archived
        $this->em
            ->method('persist')
            ->with($this->callback(static function ($persistedEntry): bool {
                self::assertTrue((bool) $persistedEntry->isArchived());

                return true;
            }));

        $res = $firefoxImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);

        $this->assertSame([
            'skipped' => 1,
            'imported' => 1,
            'queued' => 0,
        ], $firefoxImport->getSummary());
    }

    public function testImportWithRabbit(): void
    {
        $firefoxImport = $this->getFirefoxImport();
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json');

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
            ->expects($this->exactly(1))
            ->method('publish');

        $firefoxImport->setProducer($producer);

        $res = $firefoxImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 1,
        ], $firefoxImport->getSummary());
    }

    public function testImportWithRedis(): void
    {
        $firefoxImport = $this->getFirefoxImport();
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json');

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

        $queue = new RedisQueue($redisMock, 'firefox');
        $producer = new Producer($queue);

        $firefoxImport->setProducer($producer);

        $res = $firefoxImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 1,
        ], $firefoxImport->getSummary());

        $this->assertNotEmpty($redisMock->lpop('firefox'));
    }

    /**
     * @dataProvider archivedStateProvider
     */
    public function testParseQueuedEntryPreservesArchivedState(array $archiveData, bool $expectedArchived): void
    {
        $import = $this->getFirefoxImport();

        $entryRepo = $this->createMock(EntryRepository::class);
        $entryRepo->expects($this->once())
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $bookmarks = json_decode(file_get_contents(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json'), true);
        $queuedEntry = $bookmarks['children'][0]['children'][0];
        $queuedEntry += $archiveData;

        $entry = $import->parseEntry($queuedEntry);

        $this->assertNotNull($entry);
        $this->assertSame($expectedArchived, (bool) $entry->isArchived());
    }

    public static function archivedStateProvider(): array
    {
        return [
            'read' => [['is_archived' => 1], true],
            'unread' => [['is_archived' => 0], false],
            'missing state' => [[], false],
        ];
    }

    public function testImportBadFile(): void
    {
        $firefoxImport = $this->getFirefoxImport();
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/wallabag-v1.jsonx');

        $res = $firefoxImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Wallabag Browser Import: unable to read file', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    public function testImportUserNotDefined(): void
    {
        $firefoxImport = $this->getFirefoxImport(true);
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json');

        $res = $firefoxImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Wallabag Browser Import: user is not defined', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    private function getFirefoxImport(bool $unsetUser = false, int $dispatched = 0): FirefoxImport
    {
        $this->user = new User();

        $this->em = $this->createMock(EntityManager::class);

        $this->contentProxy = $this->createMock(ContentProxy::class);

        $this->tagsAssigner = $this->createMock(TagsAssigner::class);

        $dispatcher = $this->createMock(EventDispatcher::class);

        $dispatcher
            ->expects($this->exactly($dispatched))
            ->method('dispatch');

        $this->logHandler = new TestHandler();
        $logger = new Logger('test', [$this->logHandler]);

        $wallabag = new FirefoxImport($this->em, $this->contentProxy, $this->tagsAssigner, $dispatcher, $logger);

        if (false === $unsetUser) {
            $wallabag->setUser($this->user);
        }

        return $wallabag;
    }
}
