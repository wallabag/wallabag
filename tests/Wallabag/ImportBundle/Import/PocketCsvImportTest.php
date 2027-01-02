<?php

namespace Tests\Wallabag\ImportBundle\Import;

use Doctrine\ORM\EntityManager;
use M6Web\Component\RedisMock\RedisMockFactory;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Simpleue\Queue\RedisQueue;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Wallabag\CoreBundle\Entity\Entry;
use Wallabag\CoreBundle\Helper\ContentProxy;
use Wallabag\CoreBundle\Helper\TagsAssigner;
use Wallabag\CoreBundle\Repository\EntryRepository;
use Wallabag\ImportBundle\Import\PocketCsvImport;
use Wallabag\ImportBundle\Redis\Producer;
use Wallabag\UserBundle\Entity\User;

class PocketCsvImportTest extends TestCase
{
    protected $user;
    protected $em;
    protected $logHandler;
    protected $contentProxy;
    protected $tagsAssigner;

    public function testInit()
    {
        $pocketCsvImport = $this->getPocketCsvImport();

        $this->assertSame('Pocket CSV', $pocketCsvImport->getName());
        $this->assertNotEmpty($pocketCsvImport->getUrl());
        $this->assertSame('import.pocket_csv.description', $pocketCsvImport->getDescription());
    }

    public function testImportSkipsBlankCsvRows(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pocket-import-');
        $this->assertIsString($file);

        try {
            file_put_contents($file, "title,url,time_added,tags,status\nFirst,https://example.test/first,1600322788,,unread\n\nSecond,https://example.test/second,1600322789,,archive\n");

            $urls = [];
            $producer = $this->createMock(\OldSound\RabbitMqBundle\RabbitMq\ProducerInterface::class);
            $producer->expects($this->exactly(2))
                ->method('publish')
                ->willReturnCallback(static function (string $message) use (&$urls): void {
                    $urls[] = json_decode($message, true)['url'];
                });

            $import = $this->getPocketCsvImport();
            $import->setFilepath($file);
            $import->setProducer($producer);

            $this->assertTrue($import->import());
            $this->assertSame(['https://example.test/first', 'https://example.test/second'], $urls);
        } finally {
            unlink($file);
        }
    }

    public function testImportKeepsLongCsvRecordIntact(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'csv-import-');
        $this->assertIsString($file);

        try {
            $title = str_repeat('a', 11000);
            file_put_contents($file, "title,url,time_added,tags,status\n{$title},https://example.test/first,1600322788,,unread\n");

            $producer = $this->createMock(\OldSound\RabbitMqBundle\RabbitMq\ProducerInterface::class);
            $producer->expects($this->once())
                ->method('publish')
                ->with($this->callback(static function (string $message): bool {
                    return 'https://example.test/first' === json_decode($message, true)['url'];
                }));

            $import = $this->getPocketCsvImport();
            $import->setFilepath($file);
            $import->setProducer($producer);

            $this->assertTrue($import->import());
        } finally {
            unlink($file);
        }
    }

    public function testImport()
    {
        $pocketCsvImport = $this->getPocketCsvImport(false, 7);
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/pocket.csv');

        $entryRepo = $this->getMockBuilder(EntryRepository::class)
            ->disableOriginalConstructor()
            ->getMock();

        $entryRepo->expects($this->exactly(7))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->expects($this->any())
            ->method('getRepository')
            ->willReturn($entryRepo);

        $entry = $this->getMockBuilder(Entry::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->contentProxy
            ->expects($this->exactly(7))
            ->method('updateEntry')
            ->willReturn($entry);

        $res = $pocketCsvImport->import();

        $this->assertTrue($res);
        $this->assertSame(['skipped' => 0, 'imported' => 7, 'queued' => 0], $pocketCsvImport->getSummary());
    }

    public function testImportContinuesWhenFetchingContentThrowsAnError()
    {
        $pocketCsvImport = $this->getPocketCsvImport(false, 7);
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/pocket.csv');

        $entryRepo = $this->getMockBuilder(EntryRepository::class)
            ->disableOriginalConstructor()
            ->getMock();

        $entryRepo->expects($this->exactly(7))
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $this->em
            ->expects($this->any())
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(7))
            ->method('updateEntry')
            ->willThrowException(new \TypeError('trim(): Argument #1 ($string) must be of type string, array given'));

        $res = $pocketCsvImport->import();

        $this->assertTrue($res);
        $this->assertSame(['skipped' => 0, 'imported' => 7, 'queued' => 0], $pocketCsvImport->getSummary());
        $this->assertTrue($this->logHandler->hasErrorThatContains('Error trying to import an entry.'));
    }

    public function testImportAndMarkAllAsRead()
    {
        $pocketCsvImport = $this->getPocketCsvImport(false, 1);
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/pocket.csv');

        $entryRepo = $this->getMockBuilder(EntryRepository::class)
            ->disableOriginalConstructor()
            ->getMock();

        $entryRepo->expects($this->exactly(7))
            ->method('findByUrlAndUserId')
            ->will($this->onConsecutiveCalls(false, true));

        $this->em
            ->expects($this->any())
            ->method('getRepository')
            ->willReturn($entryRepo);

        $this->contentProxy
            ->expects($this->exactly(1))
            ->method('updateEntry')
            ->willReturn(new Entry($this->user));

        // check that every entry persisted are archived
        $this->em
            ->expects($this->any())
            ->method('persist')
            ->with($this->callback(fn ($persistedEntry) => (bool) $persistedEntry->isArchived()));

        $res = $pocketCsvImport
            ->setMarkAsRead(true)
            ->import();

        $this->assertTrue($res);

        $this->assertSame(['skipped' => 6, 'imported' => 1, 'queued' => 0], $pocketCsvImport->getSummary());
    }

    public function testImportWithRabbit()
    {
        $pocketCsvImport = $this->getPocketCsvImport();
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/pocket.csv');

        $entryRepo = $this->getMockBuilder(EntryRepository::class)
            ->disableOriginalConstructor()
            ->getMock();

        $entryRepo->expects($this->never())
            ->method('findByUrlAndUserId');

        $this->em
            ->expects($this->never())
            ->method('getRepository');

        $entry = $this->getMockBuilder(Entry::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->contentProxy
            ->expects($this->never())
            ->method('updateEntry');

        $producer = $this->getMockBuilder(\OldSound\RabbitMqBundle\RabbitMq\Producer::class)
            ->disableOriginalConstructor()
            ->getMock();

        $producer
            ->expects($this->exactly(7))
            ->method('publish');

        $pocketCsvImport->setProducer($producer);

        $res = $pocketCsvImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame(['skipped' => 0, 'imported' => 0, 'queued' => 7], $pocketCsvImport->getSummary());
    }

    public function testImportWithRedis()
    {
        $pocketCsvImport = $this->getPocketCsvImport();
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/pocket.csv');

        $entryRepo = $this->getMockBuilder(EntryRepository::class)
            ->disableOriginalConstructor()
            ->getMock();

        $entryRepo->expects($this->never())
            ->method('findByUrlAndUserId');

        $this->em
            ->expects($this->never())
            ->method('getRepository');

        $entry = $this->getMockBuilder(Entry::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->contentProxy
            ->expects($this->never())
            ->method('updateEntry');

        $factory = new RedisMockFactory();
        $redisMock = $factory->getAdapter(Client::class, true);

        $queue = new RedisQueue($redisMock, 'pocket_csv');
        $producer = new Producer($queue);

        $pocketCsvImport->setProducer($producer);

        $res = $pocketCsvImport->setMarkAsRead(true)->import();

        $this->assertTrue($res);
        $this->assertSame(['skipped' => 0, 'imported' => 0, 'queued' => 7], $pocketCsvImport->getSummary());

        $this->assertNotEmpty($redisMock->lpop('pocket_csv'));
    }

    public function testImportBadFile()
    {
        $pocketCsvImport = $this->getPocketCsvImport();
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/Import/wallabag-v1.jsonx');

        $res = $pocketCsvImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Pocket CSV Import: unable to read file', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    public function testImportUserNotDefined()
    {
        $pocketCsvImport = $this->getPocketCsvImport(true);
        $pocketCsvImport->setFilepath(__DIR__ . '/../fixtures/pocket.csv');

        $res = $pocketCsvImport->import();

        $this->assertFalse($res);

        $records = $this->logHandler->getRecords();
        $this->assertStringContainsString('Pocket CSV Import: user is not defined', $records[0]['message']);
        $this->assertSame('ERROR', $records[0]['level_name']);
    }

    private function getPocketCsvImport($unsetUser = false, $dispatched = 0)
    {
        $this->user = new User();

        $this->em = $this->getMockBuilder(EntityManager::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->contentProxy = $this->getMockBuilder(ContentProxy::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->tagsAssigner = $this->getMockBuilder(TagsAssigner::class)
            ->disableOriginalConstructor()
            ->getMock();

        $dispatcher = $this->getMockBuilder(EventDispatcher::class)
            ->disableOriginalConstructor()
            ->getMock();

        $dispatcher
            ->expects($this->exactly($dispatched))
            ->method('dispatch');

        $this->logHandler = new TestHandler();
        $logger = new Logger('test', [$this->logHandler]);

        $wallabag = new PocketCsvImport($this->em, $this->contentProxy, $this->tagsAssigner, $dispatcher, $logger);

        if (false === $unsetUser) {
            $wallabag->setUser($this->user);
        }

        return $wallabag;
    }
}
