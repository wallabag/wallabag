<?php

namespace Wallabag\CoreBundle\Helper;

/**
 * TCPDF downloads the images of the content.
 * The ones stored by wallabag are read from the disk instead: the instance can't always reach its own public url.
 */
class EntriesPdf extends \TCPDF
{
    private $imageLocator;

    public function __construct(InstanceImageLocator $imageLocator)
    {
        parent::__construct(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);

        $this->imageLocator = $imageLocator;
    }

    public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = [])
    {
        $localImage = $this->imageLocator->locate($file);

        if (null !== $localImage) {
            // TCPDF stops the script when it can't read an image
            if (false === @getimagesize($localImage['path'])) {
                return false;
            }

            $file = $localImage['path'];
        }

        return parent::Image($file, $x, $y, $w, $h, $type, $link, $align, $resize, $dpi, $palign, $ismask, $imgmask, $border, $fitbox, $hidden, $fitonpage, $alt, $altimgs);
    }

    public function ImageSVG($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $align = '', $palign = '', $border = 0, $fitonpage = false)
    {
        $localImage = $this->imageLocator->locate($file);

        if (null !== $localImage) {
            // given as a string, otherwise the files the SVG refers to would be read from its folder
            $file = '@' . file_get_contents($localImage['path']);
        }

        parent::ImageSVG($file, $x, $y, $w, $h, $link, $align, $palign, $border, $fitonpage);
    }
}
