<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Helper;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wallabag\Helper\DownloadImages;
use Wallabag\HttpClient\HostnameDenyList;
use Wallabag\HttpClient\HostnameDenyListHttpClient;

final class DownloadImagesTest extends TestCase
{
    public static function dataForSuccessImage(): array
    {
        return [
            'imgur' => [
                '<div><img src="http://i.imgur.com/T9qgcHc.jpg" /></div>',
                'http://imgur.com/gallery/WxtWY',
            ],
            'image with &' => [
                '<div><img src="https://i2.wp.com/www.tvaddons.ag/wp-content/uploads/2017/01/Screen-Shot-2017-01-07-at-10.17.40-PM.jpg?w=640&amp;ssl=1" /></div>',
                'https://www.tvaddons.ag/realdebrid-kodi-jarvis/',
            ],
        ];
    }

    /**
     * @dataProvider dataForSuccessImage
     */
    public function testProcessHtml(string $html, string $url): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $res = $download->processHtml(123, $html, $url);

        // this the base path of all image (since it's calculated using the entry id: 123)
        $this->assertStringContainsString('http://wallabag.io/assets/images/9/b/9b0ead26/', $res);
    }

    public function testReusesDownloadedImagesOnSubsequentSaves(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
            'response_headers' => ['Content-Type: image/png'],
        ]));
        $baseFolder = sys_get_temp_dir() . '/wallabag_test_' . uniqid();
        $download = new DownloadImages($client, $baseFolder, 'https://reader.example:4443/wallabag/', new Logger('test'));
        $url = 'https://example.com/article';

        try {
            $html = $download->processHtml(123, '<img src="https://example.com/image.png" />', $url);
            [$image] = DownloadImages::extractImagesUrlsFromHtml($html);
            $this->assertStringStartsWith('https://reader.example:4443/wallabag/assets/images/', $image);

            $this->assertSame($html, $download->processHtml(123, $html, $url));
            $this->assertSame($image, $download->processSingleImage(123, $image, $url));
            $this->assertSame(1, $client->getRequestsCount());
        } finally {
            (new Filesystem())->remove($baseFolder);
        }
    }

    public function testOnlyReusesExistingImagesForTheSameEntry(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 404]));
        $baseFolder = sys_get_temp_dir() . '/wallabag_test_' . uniqid();
        $download = new DownloadImages($client, $baseFolder, 'https://reader.example/', new Logger('test', [new TestHandler()]));
        $url = 'https://example.com/article';

        try {
            $dir = $download->getRelativePath(123);
            $image = 'https://reader.example/assets/images/' . $dir . '/image.png';
            touch($baseFolder . '/' . $dir . '/image.png');

            $this->assertFalse($download->processSingleImage(456, $image, $url));
            $this->assertFalse($download->processSingleImage(123, str_replace('reader.example', 'other.example', $image), $url));
            $this->assertFalse($download->processSingleImage(123, str_replace('image.png', 'missing.png', $image), $url));
            $this->assertSame(3, $client->getRequestsCount());
        } finally {
            (new Filesystem())->remove($baseFolder);
        }
    }

    public function testProcessHtmlWithBadImage(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse('', [
                'response_headers' => ['Content-Type: application/json'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processHtml(123, '<div><img src="http://i.imgur.com/T9qgcHc.jpg" /></div>', 'http://imgur.com/gallery/WxtWY');

        $this->assertStringContainsString('http://i.imgur.com/T9qgcHc.jpg', $res, 'Image were not replace because of content-type');
    }

    public function testProcessHtmlWithPrivateNetworkImage(): void
    {
        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages(
            new NoPrivateNetworkHttpClient(HttpClient::create()),
            sys_get_temp_dir() . '/wallabag_test',
            'http://wallabag.io/',
            $logger,
        );

        $html = '<div><img src="http://169.254.169.254/latest/meta-data/" /></div>';
        $res = $download->processHtml(123, $html, 'https://example.com/article');

        $this->assertSame($html, $res, 'Private network images should not be downloaded nor replaced.');

        $records = $logHandler->getRecords();
        $this->assertTrue($logHandler->hasErrorRecords());
        $this->assertSame('DownloadImages: Can not retrieve image, skipping.', $records[2]['message']);
    }

    public function testProcessSingleImageSkipsRedirectToPrivateNetwork(): void
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse('', [
            'http_code' => 302,
            'redirect_url' => 'http://127.0.0.1/image.jpg',
        ])));
        $download = new DownloadImages($client, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', new Logger('test'));

        $this->assertFalse($download->processSingleImage(123, 'https://example.com/image.jpg', 'https://example.com/article'));
    }

    public static function singleImage(): array
    {
        return [
            ['image/pjpeg', 'jpg'],
            ['image/jpeg', 'jpg'],
            ['image/png', 'png'],
            ['image/gif', 'gif'],
            ['image/webp', 'webp'],
        ];
    }

    /**
     * @dataProvider singleImage
     */
    public function testProcessSingleImage(string $header, string $extension): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: ' . $header],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, 'T9qgcHc.jpg', 'http://imgur.com/gallery/WxtWY');

        $this->assertStringContainsString('/assets/images/9/b/9b0ead26/ebe60399.' . $extension, $res);
    }

    public function testProcessSingleImageWithBadUrl(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 404,
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, 'T9qgcHc.jpg', 'http://imgur.com/gallery/WxtWY');

        $this->assertFalse($res, 'Image can not be found, so it will not be replaced');
    }

    public function testProcessSingleImageSkipsBlockedInitialRequest(): void
    {
        $innerClient = new MockHttpClient();
        $client = new HostnameDenyListHttpClient($innerClient, new HostnameDenyList(['blocked.example']));
        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);
        $client->setLogger($logger);
        $download = new DownloadImages($client, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $result = $download->processSingleImage(
            123,
            'https://test-user:test-password@blocked.example/image.jpg?access_token=test-query',
            'https://allowed.example/article',
        );

        $this->assertFalse($result);
        $this->assertSame(0, $innerClient->getRequestsCount());
        $this->assertTrue($logHandler->hasErrorThatContains('DownloadImages: Can not retrieve image, skipping.'));
        $records = (string) json_encode($logHandler->getRecords());
        $this->assertStringContainsString('blocked.example', $records);
        $this->assertStringNotContainsString('test-user', $records);
        $this->assertStringNotContainsString('test-password', $records);
        $this->assertStringNotContainsString('test-query', $records);
    }

    public function testProcessSingleImageSkipsBlockedRedirect(): void
    {
        $innerClient = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 302,
                'redirect_url' => 'https://blocked.example/image.jpg',
            ]),
            new MockResponse('must not be requested'),
        ]);
        $client = new HostnameDenyListHttpClient($innerClient, new HostnameDenyList(['blocked.example']));
        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);
        $download = new DownloadImages($client, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $result = $download->processSingleImage(123, 'https://allowed.example/image.jpg', 'https://allowed.example/article');

        $this->assertFalse($result);
        $this->assertSame(1, $innerClient->getRequestsCount());
        $this->assertTrue($logHandler->hasErrorThatContains('DownloadImages: Can not retrieve image, skipping.'));
    }

    public function testProcessSingleImageWithBadImage(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse('', [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, 'http://i.imgur.com/T9qgcHc.jpg', 'http://imgur.com/gallery/WxtWY');

        $this->assertFalse($res, 'Image can not be loaded, so it will not be replaced');
    }

    public function testProcessSingleImageFailAbsolute(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, '/i.imgur.com/T9qgcHc.jpg', 'imgur.com/gallery/WxtWY');

        $this->assertFalse($res, 'Absolute image can not be determined, so it will not be replaced');
    }

    public function testProcessHtmlWithUnparsableImageUrl(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $html = '<div><img src="//:0" /></div>';
        $res = $download->processHtml(123, $html, 'https://example.com/article');

        $this->assertSame($html, $res, 'Image url can not be parsed, so it will not be replaced');
        $this->assertTrue($logHandler->hasErrorThatContains('DownloadImages: Can not parse the url'));
    }

    public function testProcessHtmlWithUnparsableAndValidImageUrls(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $html = '<div><img src="//:0" /><img src="https://example.com/image.png" /></div>';
        $res = $download->processHtml(123, $html, 'https://example.com/article');

        $this->assertStringContainsString('<img src="//:0"', $res, 'Unparsable image is left untouched');
        $this->assertStringNotContainsString('https://example.com/image.png', $res, 'Valid image is replaced');
        $this->assertStringContainsString('http://wallabag.io/assets/images/9/b/9b0ead26/', $res, 'Valid image is saved locally');
        $this->assertTrue($logHandler->hasErrorThatContains('DownloadImages: Can not parse the url'));
    }

    public function testProcessRealImage(): void
    {
        $mockHttpClient = new MockHttpClient([new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg'))]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $res = $download->processSingleImage(
            123,
            'https://cdn.theconversation.com/files/157200/article/width926/gsj2rjp2-1487348607.jpg',
            'https://theconversation.com/conversation-avec-gerald-bronner-ce-nest-pas-la-post-verite-qui-nous-menace-mais-lextension-de-notre-credulite-73089',
        );

        $this->assertStringContainsString('http://wallabag.io/assets/images/9/b/9b0ead26/', $res, 'Content-Type was empty but data is ok for an image');
        $this->assertStringContainsString('DownloadImages: Checking extension (alternative)', $logHandler->getRecords()[3]['message']);
    }

    public function testProcessImageWithSrcset(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg')),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg')),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg')),
        ]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processHtml(123, '<p><img class="alignnone wp-image-1153" src="http://piketty.blog.lemonde.fr/files/2017/10/F1FR-530x375.jpg" alt="" width="628" height="444" srcset="http://piketty.blog.lemonde.fr/files/2017/10/F1FR-530x375.jpg 530w, http://piketty.blog.lemonde.fr/files/2017/10/F1FR-768x543.jpg 768w, http://piketty.blog.lemonde.fr/files/2017/10/F1FR-900x636.jpg 900w" sizes="(max-width: 628px) 100vw, 628px" /></p>', 'http://piketty.blog.lemonde.fr/2017/10/12/budget-2018-la-jeunesse-sacrifiee/');

        $this->assertStringNotContainsString('http://piketty.blog.lemonde.fr/', $res, 'Image srcset attribute were not replaced');
    }

    public function testProcessImageWithTrickySrcset(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg')),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg')),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg')),
        ]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processHtml(123, '<figure id="post-257260" class="align-none media-257260"><img src="https://cdn.css-tricks.com/wp-content/uploads/2017/08/the-critical-request.png" srcset="https://res.cloudinary.com/css-tricks/image/upload/c_scale,w_1000,f_auto,q_auto/v1501594717/the-critical-request_bqdfaa.png 1000w, https://res.cloudinary.com/css-tricks/image/upload/c_scale,w_200,f_auto,q_auto/v1501594717/the-critical-request_bqdfaa.png 200w" sizes="(min-width: 1850px) calc( (100vw - 555px) / 3 )
       (min-width: 1251px) calc( (100vw - 530px) / 2 )
       (min-width: 1086px) calc(100vw - 480px)
       (min-width: 626px)  calc(100vw - 335px)
                           calc(100vw - 30px)" alt="" /></figure>', 'https://css-tricks.com/the-critical-request/');

        $this->assertStringNotContainsString('f_auto,q_auto', $res, 'Image srcset attribute were not replaced');
    }

    public function testProcessImageWithNumericHtmlEntitySeparator(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg'), [
                'response_headers' => ['Content-Type: image/jpeg'],
            ]),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg'), [
                'response_headers' => ['Content-Type: image/jpeg'],
            ]),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg'), [
                'response_headers' => ['Content-Type: image/jpeg'],
            ]),
        ]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        // wordpress.com sites using &#038; as an &amp; alternative
        $res = $download->processHtml(123, '<img srcset="https://example.com/20191204_133626-scaled.jpg?strip=info&#038;w=600&#038;ssl=1 600w,https://example.com/20191204_133626-scaled.jpg?strip=info&#038;w=900&#038;ssl=1 900w" src="https://example.com/20191204_133626-scaled.jpg?ssl=1"/>', 'https://example.com/about/');

        $this->assertStringNotContainsString('https://example.com', $res, 'Image srcset attribute were not replaced');
    }

    public function testProcessImageWithNullPath(): void
    {
        $mockHttpClient = new MockHttpClient([new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/image-no-content-type.jpg'))]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $res = $download->processSingleImage(
            123,
            null,
            'https://framablog.org/2018/06/30/engagement-atypique/',
        );
        $this->assertFalse($res);
    }

    public function testEnsureOnlyFirstOccurrenceIsReplaced(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ]),
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ]),
        ]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);

        $html = '<img src="https://images.wsj.net/im-410981?width=860&height=573" srcset="https://images.wsj.net/im-410981?width=860&height=573&pixel_ratio=1.5 1290w" height="573" width="860" alt="" referrerpolicy="no-referrer">';
        $url = 'https://www.wsj.com/articles/5-interior-design-tips-to-max-out-your-basement-space-11633435201';

        $res = $download->processHtml(123, $html, $url);

        $this->assertSame('<img src="http://wallabag.io/assets/images/9/b/9b0ead26/6bef06fe.png" srcset="http://wallabag.io/assets/images/9/b/9b0ead26/43cc0123.png 1290w" height="573" width="860" alt="" referrerpolicy="no-referrer">', $res);
    }

    public function testProcessSingleImageWithSvg(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/modal-content.svg'), [
                'response_headers' => ['Content-Type: image/svg+xml'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, 'modal-content.svg', 'http://imgur.com/gallery/WxtWY');

        $this->assertStringContainsString('/assets/images/9/b/9b0ead26/400e29f9.svg', $res);
    }

    public function testProcessSingleImageWithBadSvg(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/svg+xml'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, 'modal-content.svg', 'http://imgur.com/gallery/WxtWY');

        $this->assertFalse($res);
    }

    public function testProcessSingleImageWithSvgOutsideSvgNamespace(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/1999/xhtml"><form action="javascript:alert(1)"><button>x</button></form></svg>';
        $mockHttpClient = new MockHttpClient([
            new MockResponse($svg, [
                'response_headers' => ['Content-Type: image/svg+xml'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test', 'http://wallabag.io/', $logger);
        $res = $download->processSingleImage(123, 'evil.svg', 'http://imgur.com/gallery/evil.svg');

        $this->assertFalse($res);
    }

    public function testRemoveImages(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $baseFolder = sys_get_temp_dir() . '/wallabag_test_' . uniqid();
        $download = new DownloadImages($mockHttpClient, $baseFolder, 'http://wallabag.io/', $logger);
        $download->processSingleImage(123, 'http://i.imgur.com/T9qgcHc.jpg', 'http://imgur.com/gallery/WxtWY');

        $this->assertDirectoryExists($baseFolder . '/9/b/9b0ead26');

        $download->removeImages(123);

        $this->assertDirectoryDoesNotExist($baseFolder . '/9/b/9b0ead26');
    }

    public function testRemoveImagesWhenNoImagesWereDownloaded(): void
    {
        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);

        $baseFolder = sys_get_temp_dir() . '/wallabag_test_' . uniqid();
        $download = new DownloadImages(new MockHttpClient(), $baseFolder, 'http://wallabag.io/', $logger);

        // the folder of the entry can not be created, like when the images folder is not writable
        touch($baseFolder . '/9');

        $download->removeImages(123);

        $this->assertFileExists($baseFolder . '/9');
        $this->assertDirectoryDoesNotExist($baseFolder . '/9/b/9b0ead26');
    }

    public function testFetchImageRecreatesTheImageWithoutStoringIt(): void
    {
        $mockHttpClient = new MockHttpClient([
            new MockResponse(file_get_contents(__DIR__ . '/../../fixtures/unnamed.png'), [
                'response_headers' => ['Content-Type: image/png'],
            ])]);

        $download = new DownloadImages($mockHttpClient, sys_get_temp_dir() . '/wallabag_test_fetch', 'http://wallabag.io/', new Logger('test', [new TestHandler()]));
        $image = $download->fetchImage('http://wallabag.io/cover.png');

        $this->assertSame('jpg', $image['extension']);
        $this->assertSame('image/jpeg', $image['mimetype']);
        $this->assertNotFalse(imagecreatefromstring($image['content']));
        $this->assertSame([], glob(sys_get_temp_dir() . '/wallabag_test_fetch/*/*/*/*'));
    }
}
