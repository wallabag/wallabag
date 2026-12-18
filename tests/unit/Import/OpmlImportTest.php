<?php

namespace Wallabag\Tests\Unit\Import;

use Doctrine\ORM\EntityManagerInterface;
use OldSound\RabbitMqBundle\RabbitMq\ProducerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallabag\Entity\FeedUrl;
use Wallabag\Entity\User;
use Wallabag\Helper\FeedFetcher;
use Wallabag\Import\OpmlImport;
use Wallabag\Repository\FeedUrlRepository;

final class OpmlImportTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;

    private FeedFetcher&MockObject $fetcher;

    private FeedUrlRepository&MockObject $feedUrlRepository;

    private User&MockObject $user;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->fetcher = $this->createMock(FeedFetcher::class);
        $this->feedUrlRepository = $this->createMock(FeedUrlRepository::class);
        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn(7);
    }

    public function testParseAndSyncImportFlatAndNestedOutlines(): void
    {
        $opml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="2.0">
    <head><title>Subscriptions</title></head>
    <body>
        <outline text="Tech" title="Tech">
            <outline type="rss" text="Feed One Text" title="Feed One Title" xmlUrl="https://example.com/feed1.xml" htmlUrl="https://example.com/" />
            <outline type="rss" text="Feed Two Text" xmlUrl="https://example.com/feed2.xml" />
        </outline>
        <outline type="rss" xmlUrl="https://example.com/feed3.xml" />
    </body>
</opml>
XML;

        $this->feedUrlRepository->method('findBy')->with(['user' => $this->user])->willReturn([]);
        $this->feedUrlRepository->method('findOneBy')->willReturn(null);

        $persisted = [];
        $this->entityManager->expects(self::exactly(3))->method('persist')->willReturnCallback(static function (FeedUrl $feed) use (&$persisted): void {
            $persisted[] = $feed;
        });
        $this->entityManager->expects(self::exactly(3))->method('flush');
        $this->fetcher->expects(self::exactly(3))->method('fetch')->willReturn(5);

        $summary = $this->createImporter()->import($this->user, $opml, true);

        self::assertSame([
            'imported' => 3,
            'queued' => 0,
            'skipped' => 0,
            'invalid' => 0,
            'fetch_errors' => 0,
        ], $summary);

        self::assertCount(3, $persisted);
        self::assertSame('Feed One Title', $persisted[0]->getTitle());
        self::assertSame('https://example.com/feed1.xml', $persisted[0]->getUrl());
        self::assertTrue($persisted[0]->isAutomatic());

        self::assertSame('Feed Two Text', $persisted[1]->getTitle());
        self::assertSame('https://example.com/feed2.xml', $persisted[1]->getUrl());

        self::assertSame('https://example.com/feed3.xml', $persisted[2]->getTitle());
        self::assertSame('https://example.com/feed3.xml', $persisted[2]->getUrl());
    }

    public function testSyncImportContinuesWhenFeedFetchFails(): void
    {
        $opml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="2.0">
    <body>
        <outline text="Broken" xmlUrl="https://broken.example.com/feed.xml" />
        <outline text="Working" xmlUrl="https://working.example.com/feed.xml" />
    </body>
</opml>
XML;

        $this->feedUrlRepository->method('findBy')->willReturn([]);
        $this->feedUrlRepository->method('findOneBy')->willReturn(null);
        $this->entityManager->expects(self::exactly(2))->method('persist');
        $this->entityManager->expects(self::exactly(2))->method('flush');
        $this->fetcher->expects(self::exactly(2))->method('fetch')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new \RuntimeException('Timeout')),
                3,
            );

        $summary = $this->createImporter()->import($this->user, $opml, false);

        self::assertSame([
            'imported' => 2,
            'queued' => 0,
            'skipped' => 0,
            'invalid' => 0,
            'fetch_errors' => 1,
        ], $summary);
    }

    public function testSkipsInvalidUrlsAndDuplicatesInFileAndDatabase(): void
    {
        $opml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="2.0">
    <body>
        <outline text="Existing" xmlUrl="https://existing.example.com/feed.xml" />
        <outline text="Invalid Scheme" xmlUrl="ftp://example.com/feed.xml" />
        <outline text="Credentials" xmlUrl="https://user:pass@example.com/feed.xml" />
        <outline text="New Feed" xmlUrl="https://new.example.com/feed.xml" />
        <outline text="New Feed Dup" xmlUrl="https://new.example.com/feed.xml" />
    </body>
</opml>
XML;

        $existingFeed = (new FeedUrl($this->user))
            ->setTitle('Existing')
            ->setUrl('https://existing.example.com/feed.xml');

        $this->feedUrlRepository->method('findBy')->with(['user' => $this->user])->willReturn([$existingFeed]);
        $this->feedUrlRepository->method('findOneBy')->willReturn(null);

        $this->entityManager->expects(self::once())->method('persist');
        $this->entityManager->expects(self::once())->method('flush');
        $this->fetcher->expects(self::once())->method('fetch')->willReturn(0);

        $summary = $this->createImporter()->import($this->user, $opml, false);

        self::assertSame([
            'imported' => 1,
            'queued' => 0,
            'skipped' => 2,
            'invalid' => 2,
            'fetch_errors' => 0,
        ], $summary);
    }

    public function testAsyncImportPublishesMessagesToProducer(): void
    {
        $opml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="2.0">
    <body>
        <outline text="Feed A" xmlUrl="https://a.example.com/rss.xml" />
        <outline text="Feed B" xmlUrl="https://b.example.com/atom.xml" />
    </body>
</opml>
XML;

        $this->feedUrlRepository->method('findBy')->willReturn([]);
        $this->entityManager->expects(self::never())->method('persist');
        $this->fetcher->expects(self::never())->method('fetch');

        $published = [];
        $producer = $this->createMock(ProducerInterface::class);
        $producer->expects(self::exactly(2))->method('publish')->willReturnCallback(static function (string $body) use (&$published): void {
            $published[] = json_decode($body, true);
        });

        $summary = $this->createImporter()->import($this->user, $opml, true, $producer);

        self::assertSame([
            'imported' => 0,
            'queued' => 2,
            'skipped' => 0,
            'invalid' => 0,
            'fetch_errors' => 0,
        ], $summary);

        self::assertSame([
            ['userId' => 7, 'url' => 'https://a.example.com/rss.xml', 'title' => 'Feed A', 'automatic' => true],
            ['userId' => 7, 'url' => 'https://b.example.com/atom.xml', 'title' => 'Feed B', 'automatic' => true],
        ], $published);
    }

    public function testThrowsOnMalformedXml(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createImporter()->import($this->user, '<opml><body><outline>', false);
    }

    public function testEmptyOpmlReturnsZeroCounts(): void
    {
        $opml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="2.0">
    <body>
        <outline text="Empty Folder" />
    </body>
</opml>
XML;

        $this->feedUrlRepository->method('findBy')->willReturn([]);

        $summary = $this->createImporter()->import($this->user, $opml, false);

        self::assertSame([
            'imported' => 0,
            'queued' => 0,
            'skipped' => 0,
            'invalid' => 0,
            'fetch_errors' => 0,
        ], $summary);
    }

    public function testImportSingleFeedSkipsDuplicate(): void
    {
        $existing = (new FeedUrl($this->user))->setTitle('Dup')->setUrl('https://dup.example.com/feed.xml');
        $this->feedUrlRepository->expects(self::once())
            ->method('findOneBy')
            ->with(['user' => $this->user, 'url' => 'https://dup.example.com/feed.xml'])
            ->willReturn($existing);
        $this->entityManager->expects(self::never())->method('persist');

        self::assertFalse($this->createImporter()->importSingleFeed($this->user, 'https://dup.example.com/feed.xml', 'Dup', false));
    }

    private function createImporter(): OpmlImport
    {
        return new OpmlImport(
            $this->entityManager,
            $this->fetcher,
            $this->feedUrlRepository,
        );
    }
}
