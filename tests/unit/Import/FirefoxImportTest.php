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
            ->expects($this->exactly(2))
            ->method('publish');

        $firefoxImport->setProducer($producer);

        $res = $firefoxImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 2,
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
            'queued' => 2,
        ], $firefoxImport->getSummary());

        $queuedEntry = json_decode((string) $redisMock->lpop('firefox'), true);

        $this->assertNotEmpty($queuedEntry['uri']);
        $this->assertSame(1, $queuedEntry['is_archived']);
    }

    public function testImportWithRedisQueuesBookmarkNextToChildren(): void
    {
        $filepath = tempnam(sys_get_temp_dir(), 'wallabag-firefox');
        file_put_contents($filepath, json_encode([
            'guid' => 'root________',
            'id' => 1,
            'children' => [
                [
                    'children' => [],
                    'other' => [
                        'guid' => 'x',
                        'id' => 2,
                        'title' => 'Example',
                        'dateAdded' => 1000000000000000,
                        'uri' => 'https://example.org/',
                    ],
                ],
            ],
        ]));

        $firefoxImport = $this->getFirefoxImport();
        $firefoxImport->setFilepath($filepath);

        $factory = new RedisMockFactory();
        $redisMock = $factory->getAdapter(Client::class, true);

        $queue = new RedisQueue($redisMock, 'firefox_next_to_children');
        $producer = new Producer($queue);

        $firefoxImport->setProducer($producer);

        $res = $firefoxImport->import();

        unlink($filepath);

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 1,
        ], $firefoxImport->getSummary());

        $queuedEntry = json_decode((string) $redisMock->lpop('firefox_next_to_children'), true);

        $this->assertSame('https://example.org/', $queuedEntry['uri']);
    }

    public function testImportWithRedisQueuesEachBookmark(): void
    {
        $firefoxImport = $this->getFirefoxImport();
        $firefoxImport->setFilepath(__DIR__ . '/../../fixtures/Import/firefox-bookmarks.json');

        $factory = new RedisMockFactory();
        $redisMock = $factory->getAdapter(Client::class, true);

        $queue = new RedisQueue($redisMock, 'firefox_bookmarks');
        $producer = new Producer($queue);

        $firefoxImport->setProducer($producer);

        $res = $firefoxImport->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 2,
        ], $firefoxImport->getSummary());

        $queuedUrls = [];

        while ($message = $redisMock->lpop('firefox_bookmarks')) {
            $queuedEntry = json_decode((string) $message, true);

            // the consumer drops every message which does not pass this validation
            $this->assertTrue($firefoxImport->validateEntry($queuedEntry));

            $queuedUrls[] = $queuedEntry['uri'];
        }

        sort($queuedUrls);

        $this->assertSame([
            'https://www.20minutes.fr/paris/4100740-20240715-jo-paris-2024-courir-capitale-maintenant-quais-fermes',
            'https://www.20minutes.fr/sport/4002755-20220928-tarn-lapins-ravagent-terrain-match-rugby-doit-etre-annule',
        ], $queuedUrls);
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
