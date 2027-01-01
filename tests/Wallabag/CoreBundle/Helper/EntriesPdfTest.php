<?php

namespace Tests\Wallabag\CoreBundle\Helper;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Wallabag\CoreBundle\Helper\EntriesPdf;
use Wallabag\CoreBundle\Helper\InstanceImageLocator;

class EntriesPdfTest extends TestCase
{
    // nothing listens there: an image can only come from the disk
    private const WALLABAG_URL = 'http://127.0.0.1:1';

    private $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('wallabag-pdf-', true);
        (new Filesystem())->mkdir($this->projectDir . '/web/assets/images/a');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    /**
     * @dataProvider dataForStoredImages
     */
    public function testStoredImageIsReadFromTheDisk(string $name, string $function)
    {
        $image = imagecreatetruecolor(4, 3);
        $function($image, $this->projectDir . '/web/assets/images/a/' . $name);

        $pdf = $this->createPdf('<p>before</p><p><img src="' . self::WALLABAG_URL . '/assets/images/a/' . $name . '"></p><p>after</p>');

        $this->assertMatchesRegularExpression('#/Subtype /Image /Width 4 /Height 3#', $pdf);
    }

    public static function dataForStoredImages(): iterable
    {
        yield 'jpeg' => ['image.jpeg', 'imagejpeg'];
        yield 'png' => ['image.png', 'imagepng'];
        yield 'gif' => ['image.gif', 'imagegif'];
        yield 'webp' => ['image.webp', 'imagewebp'];
    }

    public function testStoredTransparentPngIsReadFromTheDisk()
    {
        $image = imagecreatetruecolor(4, 3);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 64));
        imagepng($image, $this->projectDir . '/web/assets/images/a/image.png');

        $pdf = $this->createPdf('<img src="' . self::WALLABAG_URL . '/assets/images/a/image.png">');

        $this->assertMatchesRegularExpression('#/Subtype /Image /Width 4 /Height 3 .*/SMask#', $pdf);
    }

    public function testStoredSvgIsReadFromTheDisk()
    {
        file_put_contents(
            $this->projectDir . '/web/assets/images/a/image.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="#123456"/></svg>'
        );

        $pdf = $this->createPdf('<img src="' . self::WALLABAG_URL . '/assets/images/a/image.svg">');

        // the fill color of the rectangle
        $this->assertStringContainsString('0.070588 0.203922 0.337255 rg', $pdf);
    }

    /**
     * @dataProvider dataForUnreadableImages
     */
    public function testUnreadableStoredImageIsSkipped(string $content)
    {
        file_put_contents($this->projectDir . '/web/assets/images/a/image.png', $content);

        $pdf = $this->createPdf('<p>before</p><p><img src="' . self::WALLABAG_URL . '/assets/images/a/image.png"></p><p>after</p>');

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringNotContainsString('/Subtype /Image', $pdf);
    }

    public static function dataForUnreadableImages(): iterable
    {
        yield 'empty file' => [''];
        yield 'text instead of an image' => ['Not found'];
    }

    public function testImageWhichIsNotStoredIsStillSkipped()
    {
        $pdf = $this->createPdf('<p>before</p><p><img src="' . self::WALLABAG_URL . '/assets/images/a/gone.png"></p><p>after</p>');

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringNotContainsString('/Subtype /Image', $pdf);
    }

    private function createPdf(string $html): string
    {
        $pdf = new EntriesPdf(new InstanceImageLocator(self::WALLABAG_URL, $this->projectDir));
        $pdf->setCompression(false);
        $pdf->AddPage();
        $pdf->writeHTMLCell(0, 0, '', '', $html, 0, 1, 0, true, '', true);

        return $pdf->Output('', 'S');
    }
}
