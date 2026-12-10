<?php

namespace Tests\Wallabag\CoreBundle\Helper;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use PHPePub\Core\EPub;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallabag\CoreBundle\Helper\DownloadImages;
use Wallabag\CoreBundle\Helper\EpubContentCleaner;
use Wallabag\CoreBundle\Helper\EpubRemoteImages;
use Wallabag\CoreBundle\Helper\InstanceImageLocator;

class EpubContentCleanerTest extends TestCase
{
    public function testCleanReturnsXhtml()
    {
        $cleaner = new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $this->createMock(DownloadImages::class));

        $this->assertSame(
            '<p>a<br/>b' . "\u{a0}" . 'c</p><hr/>',
            $cleaner->clean($this->createMock(EPub::class), '<!-- comment --><p>a<br>b&nbsp;c<hr></p>')
        );
    }

    public function testCleanEmbedsImagesStoredByWallabag()
    {
        $imageFilename = tempnam(sys_get_temp_dir(), 'wallabag-image-');
        file_put_contents($imageFilename, 'image data');

        $locator = $this->createMock(InstanceImageLocator::class);
        $locator->method('locate')->willReturnMap([
            ['http://wallabag.example/assets/images/image.png', ['path' => $imageFilename, 'extension' => 'png', 'mimetype' => 'image/png']],
        ]);

        $book = $this->createMock(EPub::class);
        $book->expects($this->once())
            ->method('addFile')
            ->with('images/' . sha1($imageFilename) . '.png', 'image-' . sha1($imageFilename), 'image data', 'image/png');

        $result = (new EpubContentCleaner($locator, $this->createMock(DownloadImages::class)))->clean(
            $book,
            '<img src="http://wallabag.example/assets/images/image.png" srcset="http://wallabag.example/assets/images/image.png 2x"/>'
        );

        unlink($imageFilename);

        $this->assertSame('<img src="images/' . sha1($imageFilename) . '.png"/>', $result);
    }

    public function testCleanEmbedsRemoteImagesOnce()
    {
        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->expects($this->once())
            ->method('fetchImage')
            ->with('http://example.org/image.png')
            ->willReturn(['content' => 'image data', 'extension' => 'png', 'mimetype' => 'image/png']);

        $fileName = 'images/' . sha1('http://example.org/image.png') . '.png';
        $book = $this->createMock(EPub::class);
        $book->expects($this->once())
            ->method('addFile')
            ->with($fileName, 'image-' . sha1('http://example.org/image.png'), 'image data', 'image/png');

        $result = (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean(
            $book,
            '<img src="http://example.org/image.png" srcset="http://example.org/image.png 2x"/><img src="http://example.org/image.png"/>',
            'http://example.org/article'
        );

        $this->assertSame('<img src="' . $fileName . '"/><img src="' . $fileName . '"/>', $result);
    }

    public function testCleanKeepsImagesThatCanNotBeDownloaded()
    {
        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->method('fetchImage')->willReturn(null);

        $book = $this->createMock(EPub::class);
        $book->expects($this->never())->method('addFile');

        $result = (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean($book, '<img src="http://example.org/image.png"/>');

        $this->assertSame('<img src="http://example.org/image.png"/>', $result);
    }

    public function testCleanDoesNotDownloadInlineImages()
    {
        $downloadImages = $this->createMock(DownloadImages::class);
        $downloadImages->expects($this->never())->method('fetchImage');

        (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean($this->createMock(EPub::class), '<img src="data:image/png;base64,AAAA"/>');
    }

    public function testCleanStopsDownloadingImagesAfterTheDeadline()
    {
        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->expects($this->never())->method('fetchImage');

        $book = $this->createMock(EPub::class);
        $book->expects($this->never())->method('addFile');

        $result = (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean(
            $book,
            '<img src="http://example.org/image.png"/>',
            null,
            new EpubRemoteImages(microtime(true) - 1)
        );

        $this->assertSame('<img src="http://example.org/image.png"/>', $result);
    }

    public function testCleanReusesDownloadedImagesAfterTheDeadline()
    {
        $deadline = microtime(true) + 0.2;

        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->expects($this->once())
            ->method('fetchImage')
            ->willReturnCallback(static function () {
                usleep(300000);

                return ['content' => 'image data', 'extension' => 'png', 'mimetype' => 'image/png'];
            });

        $fileName = 'images/' . sha1('http://example.org/1.png') . '.png';

        $result = (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean(
            $this->createMock(EPub::class),
            '<img src="http://example.org/1.png"/><img src="http://example.org/2.png"/><img src="http://example.org/1.png"/>',
            null,
            new EpubRemoteImages($deadline)
        );

        $this->assertSame('<img src="' . $fileName . '"/><img src="http://example.org/2.png"/><img src="' . $fileName . '"/>', $result);
    }

    public function testCleanDownloadsAtMostAGivenNumberOfImages()
    {
        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->expects($this->exactly(EpubContentCleaner::MAX_REMOTE_IMAGES))->method('fetchImage')->willReturn(null);

        $content = '';
        for ($i = 0; $i < EpubContentCleaner::MAX_REMOTE_IMAGES + 5; ++$i) {
            $content .= '<img src="http://example.org/' . $i . '.png"/>';
        }

        (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean($this->createMock(EPub::class), $content);
    }

    public function testCleanGivesEachChapterItsOwnRelativeImage()
    {
        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->method('fetchImage')->willReturnCallback(static function (string $url) {
            return ['content' => 'bytes of ' . $url, 'extension' => 'png', 'mimetype' => 'image/png'];
        });

        $files = [];
        $book = $this->createMock(EPub::class);
        $book->method('addFile')->willReturnCallback(static function (string $fileName, string $fileId, string $content) use (&$files) {
            $files[$fileName] = $content;

            return true;
        });

        $cleaner = new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages);
        $remoteImages = new EpubRemoteImages();
        $chapters = [
            'http://a.example/article' => $cleaner->clean($book, '<img src="/images/logo.png"/>', 'http://a.example/article', $remoteImages),
            'http://b.example/article' => $cleaner->clean($book, '<img src="/images/logo.png"/>', 'http://b.example/article', $remoteImages),
        ];

        foreach ($chapters as $baseUrl => $chapter) {
            $this->assertSame(1, preg_match('/src="([^"]+)"/', $chapter, $matches));
            $this->assertSame('bytes of ' . UriResolver::resolve(new Uri($baseUrl), new Uri('/images/logo.png')), $files[$matches[1]]);
        }
    }

    public function testCleanDownloadsAtMostAGivenNumberOfImagesForTheWholeExport()
    {
        $downloadImages = $this->createDownloadImagesMock();
        $downloadImages->expects($this->exactly(EpubContentCleaner::MAX_REMOTE_IMAGES))->method('fetchImage')->willReturn(null);

        $cleaner = new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages);
        $remoteImages = new EpubRemoteImages();

        for ($chapter = 0; $chapter < 3; ++$chapter) {
            $content = '';
            for ($i = 0; $i < 40; ++$i) {
                $content .= '<img src="http://example.org/' . $chapter . '/' . $i . '.png"/>';
            }

            $cleaner->clean($this->createMock(EPub::class), $content, null, $remoteImages);
        }
    }

    public function testCleanSkipsImagesWithAnUnresolvableUrl()
    {
        $downloadImages = $this->createMock(DownloadImages::class);
        $downloadImages->method('resolveImageUrl')->willReturn(null);
        $downloadImages->expects($this->never())->method('fetchImage');

        $result = (new EpubContentCleaner($this->createMock(InstanceImageLocator::class), $downloadImages))->clean($this->createMock(EPub::class), '<img src="//:80/image.png"/><p>after</p>', 'http://example.org/article');

        $this->assertSame('<img src="//:80/image.png"/><p>after</p>', $result);
    }

    /**
     * @return DownloadImages&MockObject
     */
    private function createDownloadImagesMock(): DownloadImages
    {
        $downloadImages = $this->createMock(DownloadImages::class);
        $downloadImages->method('resolveImageUrl')->willReturnCallback(static function (string $url, ?string $baseUrl = null) {
            return null === $baseUrl ? $url : (string) UriResolver::resolve(new Uri($baseUrl), new Uri($url));
        });

        return $downloadImages;
    }
}
