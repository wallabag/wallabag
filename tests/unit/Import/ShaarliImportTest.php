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
use Wallabag\Import\ShaarliImport;
use Wallabag\Redis\Producer;
use Wallabag\Repository\EntryRepository;

final class ShaarliImportTest extends TestCase
{
    protected $user;

    protected $em;

    protected $logHandler;

    protected $contentProxy;

    protected $tagsAssigner;

    public function testInit(): void
    {
        $shaarliImport = $this->getShaarliImport();

        $this->assertSame('Shaarli', $shaarliImport->getName());
        $this->assertNotEmpty($shaarliImport->getUrl());
        $this->assertSame('import.shaarli.description', $shaarliImport->getDescription());
    }

    public function testImport(): void
    {
        $shaarliImport = $this->getShaarliImport(false, 2);
        $shaarliImport->setFilepath(__DIR__ . '/../../fixtures/Import/shaarli-bookmarks.html');

        $entryRepo = $this->createMock(EntryRepository::class);

        $entryRepo->expects($this->exactly(2))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->method('getRepository')
            ->willReturn($entryRepo);

        $titles = [];
        $this->contentProxy
            ->expects($this->exactly(2))
            ->method('updateEntry')
            ->willReturnCallback(static function ($entry, $url, array $content) use (&$titles): void {
                $titles[] = $content['title'];
            });

        $res = $shaarliImport->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 2,
            'queued' => 0,
        ], $shaarliImport->getSummary());
        $this->assertSame([
            'The Legacy of Firefox OS. In the two years or so since Mozilla… | by Ben Francis | Medium',
            'JO Paris 2024 : Où courir dans la capitale maintenant que les quais sont fermés ?',
        ], $titles);
    }

    public function testImportAndMarkAllAsRead(): void
    {
        $shaarliImport = $this->getShaarliImport(false, 1);
        $shaarliImport->setFilepath(__DIR__ . '/../../fixtures/Import/shaarli-bookmarks.html');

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

        $res = $shaarliImport
            ->setMarkAsRead(true)
            ->import();

        $this->assertTrue($res);

        $this->assertSame([
            'skipped' => 1,
            'imported' => 1,
            'queued' => 0,
        ], $shaarliImport->getSummary());
    }

    public function testImportWithRabbit(): void
    {
        $shaarliImport = $this->getShaarliImport();
        $shaarliImport->setFilepath(__DIR__ . '/../../fixtures/Import/shaarli-bookmarks.html');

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

        $shaarliImport->setProducer($producer);

        $res = $shaarliImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 2,
        ], $shaarliImport->getSummary());
    }

    public function testImportWithRedis(): void
    {
        $shaarliImport = $this->getShaarliImport();
        $shaarliImport->setFilepath(__DIR__ . '/../../fixtures/Import/shaarli-bookmarks.html');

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

        $queue = new RedisQueue($redisMock, 'shaarli');
        $producer = new Producer($queue);

        $shaarliImport->setProducer($producer);

        $res = $shaarliImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame([
            'skipped' => 0,
            'imported' => 0,
            'queued' => 2,
        ], $shaarliImport->getSummary());

        $this->assertNotEmpty($redisMock->lpop('shaarli'));
    }

    public function testImportBadFile(): void
    {
        $shaarliImport = $this->getShaarliImport();
        $shaarliImport->setFilepath(__DIR__ . '/../../fixtures/Import/wallabag-v1.jsonx');

        $res = $shaarliImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Wallabag HTML Import: unable to read file', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    public function testImportUserNotDefined(): void
    {
        $shaarliImport = $this->getShaarliImport(true);
        $shaarliImport->setFilepath(__DIR__ . '/../../fixtures/Import/shaarli-bookmarks.html');

        $res = $shaarliImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Wallabag HTML Import: user is not defined', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    private function getShaarliImport(bool $unsetUser = false, int $dispatched = 0): ShaarliImport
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

        $wallabag = new ShaarliImport($this->em, $this->contentProxy, $this->tagsAssigner, $dispatcher, $logger);

        if (false === $unsetUser) {
            $wallabag->setUser($this->user);
        }

        return $wallabag;
    }
}
