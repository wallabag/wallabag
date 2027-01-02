<?php

namespace Wallabag\CoreBundle\Helper;

use Html2Text\Html2Text;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\SerializerBuilder;
use PHPePub\Core\EPub;
use PHPePub\Core\Structure\OPF\DublinCore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Wallabag\CoreBundle\Entity\Entry;
use Wallabag\UserBundle\Entity\User;

/**
 * This class doesn't have unit test BUT it's fully covered by a functional test with ExportControllerTest.
 */
class EntriesExport
{
    private $wallabagUrl;
    private $logoPath;
    private $translator;
    private $tokenStorage;
    private $contentCleaner;
    private $imageLocator;
    private $downloadImages;
    private $title = '';
    private $entries = [];
    private $author = 'wallabag';
    private $language = '';

    /**
     * @param TranslatorInterface   $translator     Translator service
     * @param string                $wallabagUrl    Wallabag instance url
     * @param string                $logoPath       Path to the logo FROM THE BUNDLE SCOPE
     * @param TokenStorageInterface $tokenStorage   Needed to retrieve the current user
     * @param EpubContentCleaner    $contentCleaner Cleans the content of the entries for the EPUB
     * @param InstanceImageLocator  $imageLocator   Finds the images stored by wallabag
     * @param DownloadImages        $downloadImages Downloads the cover when it is not stored by wallabag
     */
    public function __construct(TranslatorInterface $translator, $wallabagUrl, $logoPath, TokenStorageInterface $tokenStorage, EpubContentCleaner $contentCleaner, InstanceImageLocator $imageLocator, DownloadImages $downloadImages)
    {
        $this->translator = $translator;
        $this->wallabagUrl = $wallabagUrl;
        $this->logoPath = $logoPath;
        $this->tokenStorage = $tokenStorage;
        $this->contentCleaner = $contentCleaner;
        $this->imageLocator = $imageLocator;
        $this->downloadImages = $downloadImages;
    }

    /**
     * Define entries.
     *
     * @param iterable|Entry $entries A list of entries or one entry
     *
     * @return EntriesExport
     */
    public function setEntries($entries)
    {
        if ($entries instanceof Entry) {
            $this->language = $entries->getLanguage();
            $entries = [$entries];
        }

        $this->entries = $entries;

        return $this;
    }

    /**
     * Sets the category of which we want to get articles, or just one entry.
     *
     * @param string $method Method to get articles
     *
     * @return EntriesExport
     */
    public function updateTitle($method)
    {
        $this->title = $method . ' articles';

        if ('entry' === $method) {
            $this->title = $this->entries[0]->getTitle();
        }

        return $this;
    }

    /**
     * Sets the author for one entry or category.
     *
     * The publishers are used, or the domain name if empty.
     *
     * @param string $method Method to get articles
     *
     * @return EntriesExport
     */
    public function updateAuthor($method)
    {
        if ('entry' !== $method) {
            $this->author = 'Various authors';

            return $this;
        }

        $this->author = $this->entries[0]->getDomainName();

        $publishedBy = $this->entries[0]->getPublishedBy();
        if (!empty($publishedBy)) {
            $this->author = implode(', ', $publishedBy);
        }

        return $this;
    }

    /**
     * Sets the output format.
     *
     * @param string $format
     *
     * @return Response
     */
    public function exportAs($format)
    {
        $functionName = 'produce' . ucfirst($format);
        if (method_exists($this, $functionName)) {
            return $this->$functionName();
        }

        throw new \InvalidArgumentException(sprintf('The format "%s" is not yet supported.', $format));
    }

    public function exportJsonData()
    {
        return $this->prepareSerializingContent('json');
    }

    /**
     * Use PHPePub to dump a .epub file.
     *
     * @return Response
     */
    private function produceEpub()
    {
        $user = $this->tokenStorage->getToken() ? $this->tokenStorage->getToken()->getUser() : null;
        \assert($user instanceof User);

        /*
         * Start and End of the book
         */
        $content_start =
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<html xmlns=\"http://www.w3.org/1999/xhtml\" xmlns:epub=\"http://www.idpf.org/2007/ops\">\n"
            . '<head>'
            . "<meta http-equiv=\"Default-Style\" content=\"text/html; charset=utf-8\" />\n"
            . "<title>wallabag articles book</title>\n"
            . "</head>\n"
            . "<body>\n";

        $bookEnd = "</body>\n</html>\n";

        $book = new EPub(EPub::BOOK_VERSION_EPUB3);

        /*
         * Book metadata
         */

        $book->setTitle($this->escapeXml($this->title));
        // EPub specification requires BCP47-compliant languages, thus we replace _ with -
        $book->setLanguage(str_replace('_', '-', $this->language));
        $book->setDescription('Some articles saved on my wallabag');

        $book->setAuthor($this->author, $this->author);

        // I hope this is a non-existent address :)
        $book->setPublisher('wallabag', 'wallabag');
        // Strictly not needed as the book date defaults to time().
        $book->setDate(time());
        $book->setSourceURL($this->escapeXml($this->wallabagUrl));

        $book->addDublinCoreMetadata(DublinCore::CONTRIBUTOR, 'PHP');
        $book->addDublinCoreMetadata(DublinCore::CONTRIBUTOR, 'wallabag');

        $entryIds = [];
        $entryCount = \count($this->entries);
        $i = 0;

        /*
         * Adding actual entries
         */

        $remoteImages = new EpubRemoteImages(microtime(true) + EpubContentCleaner::MAX_REMOTE_IMAGES_DURATION);

        // set tags as subjects
        foreach ($this->entries as $entry) {
            ++$i;

            /*
             * Front page
             * Set if there's only one entry in the given set
             */
            $coverImage = 1 === $entryCount ? $this->getCoverImage($entry->getPreviewPicture()) : null;
            if (null !== $coverImage) {
                $book->setCoverImage('cover.' . $coverImage['extension'], $coverImage['content'], $coverImage['mimetype']);
            }

            foreach ($entry->getTags() as $tag) {
                $book->setSubject($tag->getLabel());
            }
            $filename = sha1(sprintf('%s:%s', $entry->getUrl(), $entry->getTitle()));

            $publishedBy = $entry->getPublishedBy();
            $authors = $this->translator->trans('export.unknown');
            if (!empty($publishedBy)) {
                $authors = implode(',', $publishedBy);
            }

            $publishedAt = $entry->getPublishedAt();
            $publishedDate = $this->translator->trans('export.unknown');
            if (!empty($publishedAt)) {
                $publishedDate = $entry->getPublishedAt()->format('Y-m-d');
            }

            $readingTime = $entry->getUserReadingTime();

            $titlepage = $content_start .
                '<h1>' . $this->escapeXml($entry->getTitle()) . '</h1>' .
                '<dl>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.view.published_by')) . '</dt><dd>' . $this->escapeXml($authors) . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.published_on')) . '</dt><dd>' . $publishedDate . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.reading_time')) . '</dt><dd>' . $this->escapeXml($this->translator->trans('entry.metadata.reading_time_minutes_short', ['%readingTime%' => $readingTime])) . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.added_on')) . '</dt><dd>' . $entry->getCreatedAt()->format('Y-m-d') . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.address')) . '</dt><dd><a href="' . $this->escapeXml($entry->getUrl()) . '">' . $this->escapeXml($entry->getUrl()) . '</a></dd>' .
                '</dl>' .
                $bookEnd;
            $book->addChapter("Entry {$i} of {$entryCount}", "{$filename}_cover.html", $titlepage, true, EPub::EXTERNAL_REF_IGNORE);
            $chapter = $content_start . $this->contentCleaner->clean($book, $entry->getContent(), $entry->getUrl(), $remoteImages) . $bookEnd;

            $entryIds[] = $entry->getId();
            try {
                $book->addChapter($this->escapeXml($entry->getTitle()), "{$filename}.html", $chapter, true, EPub::EXTERNAL_REF_IGNORE);
            } catch (\Error $e) {
                $book->addChapter($this->escapeXml($entry->getTitle()), "{$filename}.html", $chapter, false, EPub::EXTERNAL_REF_IGNORE);
            }
        }

        $book->addChapter('Notices', 'Cover2.html', $content_start . $this->getExportInformation('PHPePub') . $bookEnd);

        // Could also be the ISBN number, prefered for published books, or a UUID.
        $hash = sha1(sprintf('%s:%s', $this->wallabagUrl, implode(',', $entryIds)));
        $book->setIdentifier(sprintf('urn:wallabag:%s', $hash), EPub::IDENTIFIER_URI);

        return Response::create(
            $book->getBook(),
            200,
            [
                'Content-Description' => 'File Transfer',
                'Content-type' => 'application/epub+zip',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.epub"',
                'Content-Transfer-Encoding' => 'binary',
            ]
        );
    }

    private function escapeXml($value)
    {
        return htmlspecialchars($value ?? '', \ENT_XML1 | \ENT_COMPAT, 'UTF-8', false);
    }

    /**
     * Use PHPMobi to dump a .mobi file.
     *
     * @return Response
     */
    private function produceMobi()
    {
        $mobi = new \MOBI();
        $content = new \MOBIFile();

        /*
         * Book metadata
         */
        $content->set('title', $this->title);
        $content->set('author', $this->author);
        $content->set('subject', $this->title);

        /*
         * Front page
         */
        $content->appendParagraph($this->getExportInformation('PHPMobi'));
        if (file_exists($this->logoPath)) {
            $content->appendImage(imagecreatefrompng($this->logoPath));
        }
        $content->appendPageBreak();

        /*
         * Adding actual entries
         */
        foreach ($this->entries as $entry) {
            $content->appendChapterTitle($entry->getTitle());
            $content->appendParagraph($entry->getContent());
            $content->appendPageBreak();
        }
        $mobi->setContentProvider($content);

        return Response::create(
            $mobi->toString(),
            200,
            [
                'Accept-Ranges' => 'bytes',
                'Content-Description' => 'File Transfer',
                'Content-type' => 'application/x-mobipocket-ebook',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.mobi"',
                'Content-Transfer-Encoding' => 'binary',
            ]
        );
    }

    /**
     * Use TCPDF to dump a .pdf file.
     *
     * @return Response
     */
    private function producePdf()
    {
        $user = $this->tokenStorage->getToken() ? $this->tokenStorage->getToken()->getUser() : null;
        \assert($user instanceof User);

        $pdf = new \TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);

        /*
         * Book metadata
         */
        $pdf->SetCreator(PDF_CREATOR);
        $pdf->SetAuthor($this->author);
        $pdf->SetTitle($this->title);
        $pdf->SetSubject('Articles via wallabag');
        $pdf->SetKeywords('wallabag');

        // the default fonts, Helvetica and Courier, only have the characters of Western European languages
        $pdf->setFont('dejavusanscondensed');
        $pdf->setDefaultMonospacedFont('dejavusansmono');

        /*
         * Adding actual entries
         */
        foreach ($this->entries as $entry) {
            foreach ($entry->getTags() as $tag) {
                $pdf->SetKeywords($tag->getLabel());
            }

            $publishedBy = $entry->getPublishedBy();
            $authors = $this->translator->trans('export.unknown');
            if (!empty($publishedBy)) {
                $authors = implode(',', $publishedBy);
            }

            $readingTime = $entry->getUserReadingTime();

            $pdf->addPage();
            $html = '<h1>' . $entry->getTitle() . '</h1>' .
                '<dl>' .
                '<dt>' . $this->translator->trans('entry.view.published_by') . '</dt><dd>' . $authors . '</dd>' .
                '<dt>' . $this->translator->trans('entry.metadata.reading_time') . '</dt><dd>' . $this->translator->trans('entry.metadata.reading_time_minutes_short', ['%readingTime%' => $readingTime]) . '</dd>' .
                '<dt>' . $this->translator->trans('entry.metadata.added_on') . '</dt><dd>' . $entry->getCreatedAt()->format('Y-m-d') . '</dd>' .
                '<dt>' . $this->translator->trans('entry.metadata.address') . '</dt><dd><a href="' . $entry->getUrl() . '">' . $entry->getUrl() . '</a></dd>' .
                '</dl>';
            $pdf->writeHTMLCell(0, 0, '', '', $html, 0, 1, 0, true, '', true);

            $pdf->AddPage();
            $html = '<h1>' . $entry->getTitle() . '</h1>';
            $html .= $entry->getContent();

            $pdf->writeHTMLCell(0, 0, '', '', $html, 0, 1, 0, true, '', true);
        }

        /*
         * Last page
         */
        $pdf->AddPage();
        $html = $this->getExportInformation('tcpdf');

        $pdf->writeHTMLCell(0, 0, '', '', $html, 0, 1, 0, true, '', true);

        // set image scale factor
        $pdf->setImageScale(PDF_IMAGE_SCALE_RATIO);

        return Response::create(
            $pdf->Output('', 'S'),
            200,
            [
                'Content-Description' => 'File Transfer',
                'Content-type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.pdf"',
                'Content-Transfer-Encoding' => 'binary',
            ]
        );
    }

    /**
     * Inspired from CsvFileDumper.
     *
     * @return Response
     */
    private function produceCsv()
    {
        return $this->createFileResponse(function (callable $write) {
            $write($this->toCsvLine(['Title', 'URL', 'Content', 'Tags', 'MIME Type', 'Language', 'Creation date']));

            foreach ($this->entries as $entry) {
                $write($this->toCsvLine([
                    $entry->getTitle(),
                    $entry->getURL(),
                    // keep each entry on one line, the new lines separate words
                    str_replace(["\r\n", "\r", "\n"], ' ', $entry->getContent()),
                    implode(', ', $entry->getTags()->toArray()),
                    $entry->getMimetype(),
                    $entry->getLanguage(),
                    $entry->getCreatedAt()->format('d/m/Y h:i:s'),
                ]));
            }
        }, 'application/csv', 'csv');
    }

    /**
     * Dump a JSON file.
     *
     * @return Response
     */
    private function produceJson()
    {
        return $this->createFileResponse(function (callable $write) {
            $serializer = SerializerBuilder::create()->build();
            $separator = '';

            $write('[');
            foreach ($this->entries as $entry) {
                $write($separator . $serializer->serialize($entry, 'json', SerializationContext::create()->setGroups(['entries_for_user'])));
                $separator = ',';
            }
            $write(']');
        }, 'application/json', 'json');
    }

    /**
     * Dump a XML file.
     *
     * @return Response
     */
    private function produceXml()
    {
        return Response::create(
            $this->prepareSerializingContent('xml'),
            200,
            [
                'Content-type' => 'application/xml',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.xml"',
                'Content-Transfer-Encoding' => 'UTF-8',
            ]
        );
    }

    /**
     * Dump a TXT file.
     *
     * @return Response
     */
    private function produceTxt()
    {
        return $this->createFileResponse(function (callable $write) {
            $bar = str_repeat('=', 100);

            foreach ($this->entries as $entry) {
                $html = new Html2Text($entry->getContent(), ['do_links' => 'none', 'width' => 100]);

                $write("\n\n" . $bar . "\n\n" . $entry->getTitle() . "\n\n" . $bar . "\n\n" . $html->getText());
            }
        }, 'text/plain', 'txt');
    }

    private function createFileResponse(callable $write, string $contentType, string $extension): Response
    {
        $headers = [
            'Content-type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.' . $extension . '"',
            'Content-Transfer-Encoding' => 'UTF-8',
        ];

        $path = tempnam(sys_get_temp_dir(), 'wallabag_export');

        $handle = false;

        try {
            $handle = fopen($path, 'w');

            if (false === $handle) {
                throw new \RuntimeException('The export file could not be opened.');
            }

            $write(static function (string $data) use ($handle): void {
                if (fwrite($handle, $data) !== \strlen($data)) {
                    throw new \RuntimeException('The export file could not be written completely.');
                }
            });

            if (!fclose($handle)) {
                throw new \RuntimeException('The export file could not be written completely.');
            }
        } catch (\Throwable $e) {
            if (\is_resource($handle)) {
                fclose($handle);
            }
            unlink($path);

            throw $e;
        }

        if (\is_array($this->entries)) {
            $content = file_get_contents($path);
            unlink($path);

            return Response::create($content, 200, $headers);
        }

        return (new BinaryFileResponse($path, 200, $headers))->deleteFileAfterSend(true);
    }

    private function toCsvLine(array $fields): string
    {
        $handle = fopen('php://memory', 'r+');
        fputcsv($handle, $fields, ';', '"');
        rewind($handle);
        $line = (string) stream_get_contents($handle);
        fclose($handle);

        return $line;
    }

    /**
     * Return a Serializer object for producing processes that need it (JSON & XML).
     *
     * @param string $format
     *
     * @return string
     */
    private function prepareSerializingContent($format)
    {
        $serializer = SerializerBuilder::create()->build();

        return $serializer->serialize(
            $this->entries,
            $format,
            SerializationContext::create()->setGroups(['entries_for_user'])
        );
    }

    /**
     * Return a kind of footer / information for the epub.
     *
     * @param string $type Generator of the export, can be: tdpdf, PHPePub, PHPMobi
     *
     * @return string
     */
    private function getExportInformation($type)
    {
        $info = $this->translator->trans('export.footer_template', [
            '%method%' => $type,
        ]);

        if ('tcpdf' === $type) {
            return str_replace('%IMAGE%', '<img src="' . $this->logoPath . '" />', $info);
        }

        return str_replace('%IMAGE%', '', $info);
    }

    /**
     * Return a sanitized version of the title by applying translit iconv
     * and removing non alphanumeric characters, - and space.
     *
     * @return string Sanitized filename
     */
    private function getSanitizedFilename()
    {
        $transliterator = \Transliterator::createFromRules(':: Any-Latin; :: Latin-ASCII; :: NFD; :: [:Nonspacing Mark:] Remove; :: NFC;', \Transliterator::FORWARD);

        return preg_replace('/[^A-Za-z0-9\- \']/', '', $transliterator->transliterate($this->title));
    }

    /**
     * @return array{content: string, extension: string, mimetype: string}|null
     */
    private function getCoverImage(?string $previewPicture): ?array
    {
        $localImage = $this->imageLocator->locate($previewPicture);
        if (null !== $localImage) {
            return ['content' => file_get_contents($localImage['path']), 'extension' => $localImage['extension'], 'mimetype' => $localImage['mimetype']];
        }

        return $this->downloadImages->fetchImage($previewPicture);
    }
}
