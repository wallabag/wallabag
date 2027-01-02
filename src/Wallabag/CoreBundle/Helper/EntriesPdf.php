<?php

namespace Wallabag\CoreBundle\Helper;

/**
 * TCPDF stops the script when it can't read an image.
 * Such an image is skipped here, so the rest of the article is still exported.
 */
class EntriesPdf extends \TCPDF
{
    public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = [])
    {
        try {
            return parent::Image(...\func_get_args());
        } catch (\RuntimeException $e) {
            return false;
        }
    }

    public function ImageSVG($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $align = '', $palign = '', $border = 0, $fitonpage = false)
    {
        $svg = str_starts_with($file, '@') ? substr($file, 1) : $this->getCachedFileContents($file);

        // checked before drawing: the rest of the page would be broken after an error in the middle of the image
        if (empty($svg) || !xml_parse(xml_parser_create('UTF-8'), $svg, true)) {
            return;
        }

        parent::ImageSVG(...\func_get_args());
    }

    public function Error($msg)
    {
        throw new \RuntimeException('TCPDF error: ' . $msg);
    }
}
