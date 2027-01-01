<?php

namespace Wallabag\Tests\Integration\Repository;

use Craue\ConfigBundle\Util\Config;
use Laminas\Feed\Reader\Entry\EntryInterface;
use Laminas\Feed\Reader\Exception\ExceptionInterface as ReaderException;
use Laminas\Feed\Reader\Reader;
use OldSound\RabbitMqBundle\RabbitMq\ProducerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wallabag\Entity\Entry;
use Wallabag\Entity\FeedItem;
use Wallabag\Entity\FeedUrl;
use Wallabag\Helper\ContentProxy;
use Wallabag\Helper\FeedFetcher;
use Wallabag\Helper\FeedReader;
use Wallabag\Import\FeedsImport;
use Wallabag\Tests\Integration\WallabagKernelTestCase;

class FeedFetcherPersistenceTest extends WallabagKernelTestCase
{
    public function testDiscoveryKeepsSubscriptionIdentityAndArticleHistory(): void
    {
        $em = $this->getEntityManager();
        $website = 'https://8.8.8.8/blog';
        $feed = (new FeedUrl($this->getUser('admin')))->setTitle('Reading')->setUrl($website);
        $feed->markRefreshed();
        $lastRefresh = $feed->getUpdatedAt()->getTimestamp();
        $oldPending = new FeedItem($feed, 'https://example.org/old');
        $dismissed = new FeedItem($feed, 'https://example.org/dismissed');
        $dismissed->dismiss();
        $em->persist($feed);
        $em->persist($oldPending);
        $em->persist($dismissed);

        for ($index = 0; $index < 200; ++$index) {
            $item = new FeedItem($feed, 'https://example.org/history/' . $index);
            $item->dismiss();
            $em->persist($item);
        }
        $em->flush();
        $feedId = $feed->getId();
        $pendingId = $oldPending->getId();
        $dismissedId = $dismissed->getId();

        $page = '<html><head><link rel="alternate" type="application/rss+xml" href="/rss"></head></html>';
        $rss = <<<'XML'
            <rss version="2.0"><channel><title>Reading</title>
                <item><link>https://example.org/dismissed</link><title>Already dismissed</title></item>
                <item><link>https://example.org/new</link><title>New story</title></item>
            </channel></rss>
            XML;
        $reader = new FeedReader('wallabag-test', new MockHttpClient([
            new MockResponse($page), new MockResponse($page),
            new MockResponse($page), new MockResponse($rss),
        ]));
        $items = $em->getRepository(FeedItem::class);
        $fetcher = $this->createFetcher($reader);

        try {
            $fetcher->fetch($feed);
            self::fail('Expected the invalid candidate to fail discovery.');
        } catch (ReaderException) {
            $em->clear();
            $feed = $em->find(FeedUrl::class, $feedId);
            self::assertSame($website, $feed->getUrl());
            self::assertSame($lastRefresh, $feed->getUpdatedAt()->getTimestamp());
            self::assertSame(202, $items->count([
                'feed' => $feed,
            ]));
        }

        self::assertSame(1, $fetcher->fetch($feed));
        $em->clear();
        $feed = $em->find(FeedUrl::class, $feedId);
        self::assertSame('https://8.8.8.8/rss', $feed->getUrl());
        self::assertSame(203, $items->count([
            'feed' => $feed,
        ]));
        self::assertFalse($items->find($pendingId)->isTrashed());
        self::assertTrue($items->find($dismissedId)->isTrashed());
    }

    public function testStoresOnlyImageEnclosures(): void
    {
        $em = $this->getEntityManager();
        $feed = (new FeedUrl($this->getUser('admin')))->setTitle('Images')->setUrl('https://example.org/feed');
        $em->persist($feed);
        $em->flush();

        $cases = [
            [[
                'url' => 'https://example.org/preview',
                'type' => 'Image/JPEG; charset=binary',
            ], true],
            [[
                'href' => 'https://example.org/photo.WEBP?size=64',
            ], true],
            [[
                'url' => 'https://example.org/photo.png',
                'type' => 'application/octet-stream',
            ], true],
            [[
                'url' => 'https://example.org/audio.jpg',
                'type' => 'audio/mpeg',
            ], false],
            [[
                'url' => 'https://example.org/video.jpg',
                'type' => 'video/mp4',
            ], false],
            [[
                'url' => 'https://example.org/download?file=photo.jpg',
            ], false],
            [[
                'url' => 'https://example.org/audio.ogg',
            ], false],
            [[
                'url' => 'ftp://example.org/photo.jpg',
                'type' => 'image/jpeg',
            ], false],
        ];
        $entries = [];

        foreach ($cases as $index => [$enclosure]) {
            $entry = $this->entry('https://example.org/article/' . $index);
            $entry->method('getEnclosure')->willReturn((object) $enclosure);
            $entries[] = $entry;
        }
        $reader = $this->createMock(FeedReader::class);
        $reader->method('read')->willReturn([
            'url' => $feed->getUrl(),
            'entries' => $entries,
        ]);
        $items = $em->getRepository(FeedItem::class);

        self::assertSame(\count($cases), $this->createFetcher($reader)->fetch($feed));

        foreach ($cases as $index => [$enclosure, $isImage]) {
            self::assertSame(1, $items->count([
                'feed' => $feed,
                'url' => 'https://example.org/article/' . $index,
                'image' => $isImage ? ($enclosure['url'] ?? $enclosure['href']) : null,
            ]));
        }
    }

    public function testMediaImagesPreferTheirThumbnailAndSkipAdultRatingsInheritedFromTheGroupOrTheItem(): void
    {
        $adult = '<media:rating scheme="urn:simple">adult</media:rating>';
        $image = static fn (string $inner = ''): string => '<media:content url="https://example.org/original.jpg" type="image/jpeg" width="800">' . $inner . '</media:content>';

        $this->assertMediaImages('', [
            'plain' => [$image(), 'https://example.org/original.jpg'],
            'thumbnail' => [$image('<media:thumbnail url="https://example.org/thumb.jpg"/>'), 'https://example.org/thumb.jpg'],
            'own-adult' => [$image($adult), null],
            'item-adult' => [$adult . $image(), null],
            'group-adult' => ['<media:group>' . $adult . $image() . '</media:group>', null],
            'own-nonadult' => [$adult . $image('<media:rating scheme="urn:simple">nonadult</media:rating>'), 'https://example.org/original.jpg'],
            'other-scheme' => [$image('<media:rating scheme="urn:mpaa">adult</media:rating>'), 'https://example.org/original.jpg'],
        ]);
    }

    public function testMediaImagesSkipAdultRatingsInheritedFromTheChannel(): void
    {
        $image = static fn (string $inner = ''): string => '<media:content url="https://example.org/original.jpg" type="image/jpeg">' . $inner . '</media:content>';

        $this->assertMediaImages('<media:rating scheme="urn:simple">adult</media:rating>', [
            'inherited' => [$image(), null],
            'own-nonadult' => [$image('<media:rating scheme="urn:simple">nonadult</media:rating>'), 'https://example.org/original.jpg'],
        ]);
    }

    public function testRefreshStoresAtMostTenNewArticlesAndRemembersTheirUrls(): void
    {
        $em = $this->getEntityManager();
        $feed = (new FeedUrl($this->getUser('admin')))->setTitle('Collection')->setUrl('https://example.org/feed');
        $em->persist($feed);
        $em->flush();

        $entries = [$this->entry('https://example.org/1'), $this->entry('ftp://example.org/invalid')];

        for ($index = 1; $index <= 11; ++$index) {
            $entries[] = $this->entry('https://example.org/' . $index);
        }

        $reader = $this->createMock(FeedReader::class);
        $reader->method('read')->willReturn([
            'url' => $feed->getUrl(),
            'entries' => $entries,
        ]);
        $items = $em->getRepository(FeedItem::class);
        $fetcher = $this->createFetcher($reader);

        self::assertSame(10, $fetcher->fetch($feed));
        self::assertCount(10, $items->findPending($feed));
        self::assertSame(1, $fetcher->fetch($feed));
        self::assertSame(0, $fetcher->fetch($feed));
        self::assertCount(11, $items->findPending($feed));
        self::assertNotNull($feed->getUpdatedAt());
    }

    public function testAutomaticCollectionStaysWithinTheFirstTenValidEntries(): void
    {
        $em = $this->getEntityManager();
        $owner = $this->getUser('admin');
        $feed = (new FeedUrl($owner))->setTitle('Automatic collection')->setUrl('https://example.org/automatic')->setAutomatic(true);
        $articleUrl = 'https://example.org/article/';
        $older = new FeedItem($feed, $articleUrl . '12');
        $older->dismiss();
        $em->persist($feed);
        $em->persist($older);

        for ($index = 0; $index < 200; ++$index) {
            $item = new FeedItem($feed, 'https://example.org/obsolete/' . $index);
            $item->dismiss();
            $em->persist($item);
        }
        $em->flush();

        $publishedAt = new \DateTime('2020-05-01T14:00:00+02:00');
        $first = $this->entry($articleUrl . '1');
        $first->method('getDateCreated')->willReturn($publishedAt);
        $entries = [$this->entry('ftp://example.org/invalid'), $first, $first];

        for ($index = 2; $index <= 12; ++$index) {
            $entries[] = $this->entry($articleUrl . $index);
        }
        $reader = $this->createMock(FeedReader::class);
        $reader->method('read')->willReturnCallback(static function (string $url) use (&$entries): array {
            return [
                'url' => $url,
                'entries' => $entries,
            ];
        });
        $scrapedDate = new \DateTime('2021-01-01 12:00:00');
        $content = $this->createMock(ContentProxy::class);
        $content->method('updateEntry')->willReturnCallback(static function (Entry $entry) use ($scrapedDate): void {
            $entry->setPublishedAt($scrapedDate);
        });
        static::getContainer()->set(ContentProxy::class, $content);
        $items = $em->getRepository(FeedItem::class);
        $fetcher = $this->createFetcher($reader);

        self::assertSame(9, $fetcher->fetch($feed));
        self::assertSame(0, $fetcher->fetch($feed));
        array_unshift($entries, $this->entry($articleUrl . 'new'));
        self::assertSame(1, $fetcher->fetch($feed));
        self::assertSame(0, $fetcher->fetch($feed));

        $entriesRepository = $em->getRepository(Entry::class);
        $em->clear();
        $saved = $entriesRepository->findOneBy([
            'user' => $owner->getId(),
            'url' => $articleUrl . '1',
        ]);
        \assert($saved instanceof Entry);
        self::assertSame($publishedAt->getTimestamp(), $saved->getPublishedAt()->getTimestamp());
        self::assertNotSame($publishedAt->getTimestamp(), $saved->getCreatedAt()->getTimestamp());
        $undated = $entriesRepository->findOneBy([
            'user' => $owner->getId(),
            'url' => $articleUrl . '2',
        ]);
        \assert($undated instanceof Entry);
        self::assertSame($scrapedDate->getTimestamp(), $undated->getPublishedAt()->getTimestamp());
        self::assertNull($entriesRepository->findOneBy([
            'user' => $owner->getId(),
            'url' => $articleUrl . '10',
        ]));
        self::assertNotNull($entriesRepository->findOneBy([
            'user' => $owner->getId(),
            'url' => $articleUrl . 'new',
        ]));
        self::assertNotNull($items->find($older->getId()));
        self::assertCount(0, $items->findPending($feed));
    }

    public function testTitleGeneratedFromTheDescriptionIsOnlyAFallbackWhenSavingTheArticle(): void
    {
        $em = $this->getEntityManager();
        $owner = $this->getUser('admin');
        $feed = (new FeedUrl($owner))->setTitle('Toots')->setUrl('https://example.org/toots');
        $em->persist($feed);
        $em->flush();

        $entries = [];

        foreach (['fetched', 'failing'] as $name) {
            $entry = $this->entry('https://example.org/toot/' . $name);
            $entry->method('getDescription')->willReturn('<p>A ' . $name . ' toot without a title</p>');
            $entries[] = $entry;
        }
        $titled = $this->entry('https://example.org/toot/titled');
        $titled->method('getTitle')->willReturn('Feed title');
        $entries[] = $titled;
        $reader = $this->createMock(FeedReader::class);
        $reader->method('read')->willReturn(['url' => $feed->getUrl(), 'entries' => $entries]);

        $content = $this->createMock(ContentProxy::class);
        $content->method('updateEntry')->willReturnCallback(static function (Entry $entry, string $url, array $content): void {
            if (!str_ends_with($url, 'failing')) {
                $entry->setTitle($content['title'] ?? 'Fetched title');
            }
        });
        static::getContainer()->set(ContentProxy::class, $content);

        self::assertSame(3, $this->createFetcher($reader)->fetch($feed));

        $items = $em->getRepository(FeedItem::class);
        $import = static::getContainer()->get(FeedsImport::class);
        $expected = [
            'fetched' => ['A fetched toot without a title', 'Fetched title'],
            'failing' => ['A failing toot without a title', 'A failing toot without a title'],
            'titled' => ['Feed title', 'Feed title'],
        ];

        foreach ($expected as $name => [$listTitle, $savedTitle]) {
            $item = $items->findOneBy(['feed' => $feed, 'url' => 'https://example.org/toot/' . $name]);
            self::assertSame($listTitle, $item->getTitle());

            $import->importItem($owner, $item->getUrl(), $item->getTitle(), null, null, $item->isTitleGenerated());
            $em->flush();

            $saved = $em->getRepository(Entry::class)->findOneBy(['user' => $owner->getId(), 'url' => $item->getUrl()]);
            self::assertInstanceOf(Entry::class, $saved);
            self::assertSame($savedTitle, $saved->getTitle());
        }
    }

    /**
     * @param array<string, array{string, ?string}> $items
     */
    private function assertMediaImages(string $channelXml, array $items): void
    {
        $em = $this->getEntityManager();
        $feed = (new FeedUrl($this->getUser('admin')))->setTitle('Toots')->setUrl('https://example.org/toots');
        $em->persist($feed);
        $em->flush();

        $xml = '<?xml version="1.0"?><rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>Toots</title><link>https://example.org</link>' . $channelXml;

        foreach ($items as $name => [$itemXml]) {
            $xml .= '<item><link>https://example.org/toot/' . $name . '</link>' . $itemXml . '</item>';
        }

        $reader = $this->createMock(FeedReader::class);
        $reader->method('read')->willReturn([
            'url' => $feed->getUrl(),
            'entries' => iterator_to_array(Reader::importString($xml . '</channel></rss>')),
        ]);

        self::assertSame(\count($items), $this->createFetcher($reader)->fetch($feed));

        foreach ($items as $name => [, $expected]) {
            $item = $em->getRepository(FeedItem::class)->findOneBy(['feed' => $feed, 'url' => 'https://example.org/toot/' . $name]);
            self::assertSame($expected, $item->getImage(), $name);
        }
    }

    private function createFetcher(FeedReader $reader): FeedFetcher
    {
        $em = $this->getEntityManager();

        return new FeedFetcher(
            $em,
            $em->getRepository(FeedItem::class),
            $reader,
            static::getContainer()->get(FeedsImport::class),
            $this->createMock(Config::class),
            $this->createMock(ProducerInterface::class),
            $this->createMock(ProducerInterface::class),
        );
    }

    private function entry(string $url): EntryInterface&MockObject
    {
        $entry = $this->createMock(EntryInterface::class);
        $entry->method('getLink')->willReturn($url);

        return $entry;
    }
}
