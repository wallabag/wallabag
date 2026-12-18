<?php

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
use Wallabag\Import\ChromeImport;
use Wallabag\Redis\Producer;
use Wallabag\Repository\EntryRepository;

final class ChromeImportTest extends TestCase
{
    protected $user;

    protected $em;

    protected $logHandler;

    protected $contentProxy;

    protected $tagsAssigner;

    public function testInit(): void
    {
        $chromeImport = $this->getChromeImport();

        $this->assertSame('Chrome', $chromeImport->getName());
        $this->assertNotEmpty($chromeImport->getUrl());
        $this->assertSame('import.chrome.description', $chromeImport->getDescription());
    }

    public function testImport(): void
    {
        $chromeImport = $this->getChromeImport(false, 1);
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/chrome-bookmarks');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(1))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(1))
            ->method('updateEntry');

        $res = $chromeImport->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 1,
            'queued' => 0,
        ], $chromeImport->getSummary());
    }

    public function testImportAndMarkAllAsRead(): void
    {
        $chromeImport = $this->getChromeImport(false, 1);
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/chrome-bookmarks');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(1))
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

        $res = $chromeImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);

        $this->assertSame([
            'skipped' => 0,
            'imported' => 1,
            'queued' => 0,
        ], $chromeImport->getSummary());
    }

    public function testImportWithRabbit(): void
    {
        $chromeImport = $this->getChromeImport();
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/chrome-bookmarks');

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

        $chromeImport->setProducer($producer);

        $res = $chromeImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 1,
        ], $chromeImport->getSummary());
    }

    public function testImportWithRedis(): void
    {
        $chromeImport = $this->getChromeImport();
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/chrome-bookmarks');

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

        $queue = new RedisQueue($redisMock, 'chrome');
        $producer = new Producer($queue);

        $chromeImport->setProducer($producer);

        $res = $chromeImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 1,
        ], $chromeImport->getSummary());

        $this->assertNotEmpty($redisMock->lpop('chrome'));
    }

    public function testImportWithRedisQueuesEachBookmark(): void
    {
        $chromeImport = $this->getChromeImport();
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/chrome-bookmarks');

        $factory = new RedisMockFactory();
        $redisMock = $factory->getAdapter(Client::class, true);

        $queue = new RedisQueue($redisMock, 'chrome_bookmarks');
        $producer = new Producer($queue);

        $chromeImport->setProducer($producer);

        $res = $chromeImport->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 1,
        ], $chromeImport->getSummary());

        $queuedUrls = [];

        while ($message = $redisMock->lpop('chrome_bookmarks')) {
            $queuedEntry = json_decode((string) $message, true);

            // the consumer drops every message which does not pass this validation
            $this->assertTrue($chromeImport->validateEntry($queuedEntry));

            $queuedUrls[] = $queuedEntry['url'];
        }

        sort($queuedUrls);

        $this->assertSame([
            'https://www.20minutes.fr/sport/3256363-20220321-tournoi-vi-nations-trophee-gagne-xv-france-fini-fond-seine',
        ], $queuedUrls);
    }

    public function testImportBadFile(): void
    {
        $chromeImport = $this->getChromeImport();
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/wallabag-v1.jsonx');

        $res = $chromeImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Wallabag Browser Import: unable to read file', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    public function testImportUserNotDefined(): void
    {
        $chromeImport = $this->getChromeImport(true);
        $chromeImport->setFilepath(__DIR__ . '/../../fixtures/Import/chrome-bookmarks');

        $res = $chromeImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Wallabag Browser Import: user is not defined', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    private function getChromeImport(bool $unsetUser = false, int $dispatched = 0): ChromeImport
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

        $wallabag = new ChromeImport($this->em, $this->contentProxy, $this->tagsAssigner, $dispatcher, $logger);

        if (false === $unsetUser) {
            $wallabag->setUser($this->user);
        }

        return $wallabag;
    }
}
