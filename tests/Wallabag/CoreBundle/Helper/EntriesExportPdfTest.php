<?php

namespace Tests\Wallabag\CoreBundle\Helper;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Wallabag\CoreBundle\Entity\Config;
use Wallabag\CoreBundle\Entity\Entry;
use Wallabag\CoreBundle\Helper\DownloadImages;
use Wallabag\CoreBundle\Helper\EntriesExport;
use Wallabag\CoreBundle\Helper\EpubContentCleaner;
use Wallabag\CoreBundle\Helper\InstanceImageLocator;
use Wallabag\UserBundle\Entity\User;

class EntriesExportPdfTest extends TestCase
{
    /**
     * @dataProvider dataForUnreadableImages
     */
    public function testPdfWithAnUnreadableImage(string $image)
    {
        $user = new User();
        $user->setConfig(new Config($user));
        $user->getConfig()->setReadingSpeed(200);

        $entry = new Entry($user);
        $entry->setTitle('Article');
        $entry->setContent('<p>before</p><p><img src="' . $image . '"></p><p>after</p>');
        $entry->setCreatedAt(new \DateTime());

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);

        $export = new EntriesExport(
            $translator,
            'https://app.wallabag.it',
            '',
            $tokenStorage,
            $this->createMock(EpubContentCleaner::class),
            $this->createMock(InstanceImageLocator::class),
            $this->createMock(DownloadImages::class)
        );

        $response = $export->setEntries([$entry])->exportAs('pdf');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        preg_match_all('/stream\n(.*?)\nendstream/s', $response->getContent(), $streams);
        // with some fonts the text is written in UTF-16
        $text = str_replace("\0", '', implode("\n", array_map(static fn (string $stream): string => (string) @gzuncompress($stream), $streams[1])));

        $this->assertSame(1, preg_match('/\(before\)(.*?)\(after\)/s', $text, $matches));
        // "q" saves the graphics state and "Q" restores it: without the "Q", the clipping region of the image also hides the text after it
        $this->assertSame(preg_match_all('/\bq\b/', $matches[1]), preg_match_all('/\bQ\b/', $matches[1]), 'The paragraph after the image is hidden.');
    }

    public static function dataForUnreadableImages(): iterable
    {
        yield 'text instead of an image' => ['data:image/png;base64,' . base64_encode('Not found')];
        yield 'SVG not recognized as one' => ['data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>')];
        yield 'HTML page instead of an SVG' => ['data:image/svg;base64,' . base64_encode('<html><p>Not found<br></html>')];
        yield 'truncated SVG' => ['data:image/svg;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="50" height="50"><g><rect width="50" height="50"/>')];
    }
}
