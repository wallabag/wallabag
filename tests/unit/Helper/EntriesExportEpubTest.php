<?php

namespace Wallabag\Tests\Unit\Helper;

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Helper\DownloadImages;
use Wallabag\Helper\EntriesExport;
use Wallabag\Helper\EpubContentCleaner;
use Wallabag\Helper\InstanceImageLocator;

final class EntriesExportEpubTest extends TestCase
{
    public function testArticleRevisionCanBeCheckedWithoutGeneratingEpub(): void
    {
        $cleaner = $this->createMock(EpubContentCleaner::class);
        $cleaner->expects($this->never())->method('clean');

        $downloadImages = $this->createMock(DownloadImages::class);
        $downloadImages->expects($this->never())->method('fetchImage');

        $entry = $this->createMock(Entry::class);
        $entry->method('getId')->willReturn(1);
        $entry->method('getUserId')->willReturn(1);
        $entry->method('getUrl')->willReturn('https://example.org/article');
        $entry->method('getTitle')->willReturn('Article');
        $entry->method('getLanguage')->willReturn('en');
        $entry->method('getDomainName')->willReturn('example.org');
        $entry->method('getCreatedAt')->willReturn(new \DateTime('2026-01-01'));
        $entry->method('getContent')->willReturnOnConsecutiveCalls('<p>original</p>', '<p>original</p>', '<p>changed</p>');

        $export = new EntriesExport(
            $this->createMock(TranslatorInterface::class),
            'https://app.wallabag.it',
            '',
            $this->createMock(TokenStorageInterface::class),
            $cleaner,
            $this->createMock(InstanceImageLocator::class),
            $downloadImages,
        );

        $head = $export->exportEntryEpub($entry, Request::create('/', 'HEAD'));
        $etag = $head->getEtag();
        $this->assertNotNull($etag);
        $this->assertSame(200, $head->getStatusCode());
        $this->assertSame('', $head->getContent());

        $conditional = $export->exportEntryEpub($entry, Request::create('/', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]));
        $this->assertSame(304, $conditional->getStatusCode());
        $this->assertSame('', $conditional->getContent());

        $changed = $export->exportEntryEpub($entry, Request::create('/', 'HEAD', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]));
        $this->assertSame(200, $changed->getStatusCode());
        $this->assertNotSame($etag, $changed->getEtag());
    }

    public function testEpubWithAnElementTooBigToBeSplit(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $cleaner = $this->createMock(EpubContentCleaner::class);
        $cleaner->method('clean')->willReturnArgument(1);

        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn(new User());
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);

        $entry = $this->createMock(Entry::class);
        $entry->method('getId')->willReturn(1);
        $entry->method('getUrl')->willReturn('https://example.org/article');
        $entry->method('getTitle')->willReturn('Article');
        $entry->method('getTags')->willReturn(new ArrayCollection());
        $entry->method('getPublishedBy')->willReturn([]);
        $entry->method('getPublishedAt')->willReturn(null);
        $entry->method('getCreatedAt')->willReturn(new \DateTime());
        $entry->method('getUserReadingTime')->willReturn(5.0);
        $entry->method('getPreviewPicture')->willReturn(null);
        $entry->method('getContent')->willReturn('<pre>' . str_repeat("line of code\n", 30000) . '</pre><p>after</p>');

        $export = new EntriesExport(
            $translator,
            'https://app.wallabag.it',
            '',
            $tokenStorage,
            $cleaner,
            $this->createMock(InstanceImageLocator::class),
            $this->createMock(DownloadImages::class),
        );

        $response = $export->setEntries([$entry])->exportAs('epub');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/epub+zip', $response->headers->get('Content-type'));
    }
}
