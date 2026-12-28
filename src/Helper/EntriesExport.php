<?php

namespace Wallabag\Helper;

use Html2Text\Html2Text;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\SerializerBuilder;
use League\HTMLToMarkdown\HtmlConverter;
use PHPePub\Core\EPub;
use PHPePub\Core\Structure\OPF\DublinCore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;

/**
 * This class doesn't have unit test BUT it's fully covered by a functional test with ExportControllerTest.
 */
class EntriesExport
{
    private $title = '';

    private $entries = [];

    private $author = 'wallabag';

    private $language = '';

    private ?User $user = null;

    /**
     * @param TranslatorInterface   $translator     Translator service
     * @param string                $wallabagUrl    Wallabag instance url
     * @param string                $logoPath       Path to the logo FROM THE BUNDLE SCOPE
     * @param TokenStorageInterface $tokenStorage   Needed to retrieve the current user
     * @param EpubContentCleaner    $contentCleaner Cleans the content of the entries for the EPUB
     * @param InstanceImageLocator  $imageLocator   Finds the images stored by wallabag
     * @param DownloadImages        $downloadImages Downloads the cover when it is not stored by wallabag
     */
    public function __construct(
        private readonly TranslatorInterface $translator,
        private $wallabagUrl,
        private $logoPath,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly EpubContentCleaner $contentCleaner,
        private readonly InstanceImageLocator $imageLocator,
        private readonly DownloadImages $downloadImages,
    ) {
    }

    /**
     * Explicitly set the user the export is for.
     *
     * Required when exporting outside an authenticated request (e.g. the OPDS
     * catalog, which authenticates via feed token under PUBLIC_ACCESS and so has
     * no security token). When unset, the user is read from the token storage,
     * preserving the behaviour for session-authenticated callers.
     */
    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    /**
     * Define entries.
     *
     * @param array|Entry $entries An array of entries or one entry
     */
    public function setEntries($entries): static
    {
        if (!\is_array($entries)) {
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
     */
    public function updateTitle($method): static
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
     */
    public function updateAuthor($method): static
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

        throw new \InvalidArgumentException(\sprintf('The format "%s" is not yet supported.', $format));
    }

    /**
     * Validate the saved article revision, not the generated ZIP bytes. EPUB
     * timestamps and downloaded images can differ between exports of the same
     * article. HEAD and matching If-None-Match requests need not build the EPUB.
     */
    public function exportEntryEpub(Entry $entry, Request $request): Response
    {
        $this->setEntries($entry)->updateTitle('entry')->updateAuthor('entry');

        $etag = hash('sha256', serialize([
            'wallabag-epub-v1',
            $this->wallabagUrl,
            $request->getLocale(),
            $entry->getId(),
            $entry->getUserId(),
            $entry->getTitle(),
            $entry->getUrl(),
            $entry->getContent(),
            $entry->getLanguage(),
            $entry->getDomainName(),
            $entry->getPublishedBy(),
            $entry->getPublishedAt()?->format('Y-m-d'),
            $entry->getCreatedAt()->format('Y-m-d'),
            $entry->getUserReadingTime(),
            $entry->getTagsLabel(),
            $entry->getPreviewPicture(),
        ]));

        $response = new Response('', Response::HTTP_OK, $this->getEpubHeaders());
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setEtag($etag, true);

        if ($response->isNotModified($request) || $request->isMethod('HEAD')) {
            return $response;
        }

        $content = $this->produceEpub()->getContent();
        \assert(\is_string($content));
        $response->setContent($content);
        $response->headers->set('Content-Length', (string) \strlen($content));

        return $response;
    }

    public function exportJsonData()
    {
        return $this->prepareSerializingContent('json');
    }

    /**
     * Use PHPePub to dump a .epub file.
     */
    private function produceEpub(): Response
    {
        $user = $this->user ?? ($this->tokenStorage->getToken() ? $this->tokenStorage->getToken()->getUser() : null);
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
            $filename = sha1(\sprintf('%s:%s', $entry->getUrl(), $entry->getTitle()));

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

            $tagLabels = array_map(static fn ($tag) => $tag->getLabel(), $entry->getTags()->toArray());

            $titlepage = $content_start .
                '<h1>' . $this->escapeXml($entry->getTitle()) . '</h1>' .
                '<dl>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.view.published_by')) . '</dt><dd>' . $this->escapeXml($authors) . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.published_on')) . '</dt><dd>' . $publishedDate . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.reading_time')) . '</dt><dd>' . $this->escapeXml($this->translator->trans('entry.metadata.reading_time_minutes_short', [
                    '%readingTime%' => $readingTime,
                ])) . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.added_on')) . '</dt><dd>' . $entry->getCreatedAt()->format('Y-m-d') . '</dd>' .
                '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.address')) . '</dt><dd><a href="' . $this->escapeXml($entry->getUrl()) . '">' . $this->escapeXml($entry->getUrl()) . '</a></dd>' .
                (!empty($tagLabels) ? '<dt>' . $this->escapeXml($this->translator->trans('entry.metadata.tags')) . '</dt><dd>' . $this->escapeXml(implode(', ', $tagLabels)) . '</dd>' : '') .
                '</dl>' .
                $bookEnd;
            $book->addChapter("Entry {$i} of {$entryCount}", "{$filename}_cover.html", $titlepage, true, EPub::EXTERNAL_REF_IGNORE);
            $chapter = $content_start . $this->contentCleaner->clean($book, $entry->getContent()) . $bookEnd;

            $entryIds[] = $entry->getId();

            try {
                $book->addChapter($this->escapeXml($entry->getTitle()), "{$filename}.html", $chapter, true, EPub::EXTERNAL_REF_IGNORE);
            } catch (\Error $e) {
                $book->addChapter($this->escapeXml($entry->getTitle()), "{$filename}.html", $chapter, false, EPub::EXTERNAL_REF_IGNORE);
            }
        }

        $book->addChapter('Notices', 'Cover2.html', $content_start . $this->getExportInformation('PHPePub') . $bookEnd);

        // Could also be the ISBN number, prefered for published books, or a UUID.
        $hash = sha1(\sprintf('%s:%s', $this->wallabagUrl, implode(',', $entryIds)));
        $book->setIdentifier(\sprintf('urn:wallabag:%s', $hash), EPub::IDENTIFIER_URI);

        return new Response(
            $book->getBook(),
            200,
            $this->getEpubHeaders(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function getEpubHeaders(): array
    {
        return [
            'Content-Description' => 'File Transfer',
            'Content-type' => 'application/epub+zip',
            'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.epub"',
            'Content-Transfer-Encoding' => 'binary',
        ];
    }

    /**
     * Use TCPDF to dump a .pdf file.
     */
    private function producePdf(): Response
    {
        $user = $this->user ?? ($this->tokenStorage->getToken() ? $this->tokenStorage->getToken()->getUser() : null);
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

            $tagLabels = array_map(static fn ($tag) => $tag->getLabel(), $entry->getTags()->toArray());

            $pdf->addPage();
            $html = '<h1>' . $entry->getTitle() . '</h1>' .
                '<dl>' .
                '<dt>' . $this->translator->trans('entry.view.published_by') . '</dt><dd>' . $authors . '</dd>' .
                '<dt>' . $this->translator->trans('entry.metadata.reading_time') . '</dt><dd>' . $this->translator->trans('entry.metadata.reading_time_minutes_short', [
                    '%readingTime%' => $readingTime,
                ]) . '</dd>' .
                '<dt>' . $this->translator->trans('entry.metadata.added_on') . '</dt><dd>' . $entry->getCreatedAt()->format('Y-m-d') . '</dd>' .
                '<dt>' . $this->translator->trans('entry.metadata.address') . '</dt><dd><a href="' . $entry->getUrl() . '">' . $entry->getUrl() . '</a></dd>' .
                (!empty($tagLabels) ? '<dt>' . $this->translator->trans('entry.metadata.tags') . '</dt><dd>' . implode(', ', $tagLabels) . '</dd>' : '') .
                '</dl>';
            $pdf->writeHTMLCell(0, 0, null, null, $html, 0, 1);

            $pdf->AddPage();
            $html = '<h1>' . $entry->getTitle() . '</h1>';
            $html .= $entry->getContent();

            $pdf->writeHTMLCell(0, 0, null, null, $html, 0, 1);
        }

        /*
         * Last page
         */
        $pdf->AddPage();
        $html = $this->getExportInformation('tcpdf');

        $pdf->writeHTMLCell(0, 0, null, null, $html, 0, 1);

        // set image scale factor
        $pdf->setImageScale(PDF_IMAGE_SCALE_RATIO);

        return new Response(
            $pdf->Output('', 'S'),
            200,
            [
                'Content-Description' => 'File Transfer',
                'Content-type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.pdf"',
                'Content-Transfer-Encoding' => 'binary',
            ],
        );
    }

    /**
     * Inspired from CsvFileDumper.
     */
    private function produceCsv(): Response
    {
        $delimiter = ';';
        $enclosure = '"';
        $handle = fopen('php://memory', 'b+r');

        fputcsv($handle, ['Title', 'URL', 'Content', 'Tags', 'MIME Type', 'Language', 'Creation date'], $delimiter, $enclosure, '');

        foreach ($this->entries as $entry) {
            fputcsv(
                $handle,
                [
                    $entry->getTitle(),
                    $entry->getURL(),
                    // remove new line to avoid crazy results
                    str_replace(["\r\n", "\r", "\n"], '', $entry->getContent()),
                    implode(', ', $entry->getTags()->toArray()),
                    $entry->getMimetype(),
                    $entry->getLanguage(),
                    $entry->getCreatedAt()->format('d/m/Y H:i:s'),
                ],
                $delimiter,
                $enclosure,
                '',
            );
        }

        rewind($handle);
        $output = stream_get_contents($handle);
        fclose($handle);

        return new Response(
            $output,
            200,
            [
                'Content-type' => 'application/csv',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.csv"',
                'Content-Transfer-Encoding' => 'UTF-8',
            ],
        );
    }

    /**
     * Dump a JSON file.
     */
    private function produceJson(): Response
    {
        return new Response(
            $this->prepareSerializingContent('json'),
            200,
            [
                'Content-type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.json"',
                'Content-Transfer-Encoding' => 'UTF-8',
            ],
        );
    }

    /**
     * Dump a XML file.
     */
    private function produceXml(): Response
    {
        return new Response(
            $this->prepareSerializingContent('xml'),
            200,
            [
                'Content-type' => 'application/xml',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.xml"',
                'Content-Transfer-Encoding' => 'UTF-8',
            ],
        );
    }

    /**
     * Dump a TXT file.
     */
    private function produceTxt(): Response
    {
        $content = '';
        $bar = str_repeat('=', 100);

        foreach ($this->entries as $entry) {
            $content .= "\n\n" . $bar . "\n\n" . $entry->getTitle() . "\n\n" . $bar . "\n\n";
            $html = new Html2Text($entry->getContent(), [
                'do_links' => 'none',
                'width' => 100,
            ]);
            $content .= $html->getText();
        }

        return new Response(
            $content,
            200,
            [
                'Content-type' => 'text/plain',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.txt"',
                'Content-Transfer-Encoding' => 'UTF-8',
            ],
        );
    }

    /**
     * Dump a Markdown file.
     */
    private function produceMd(): Response
    {
        $content = '';
        $separator = '';
        $converter = new HtmlConverter();
        $converter->getConfig()->setOption('strip_tags', true);

        foreach ($this->entries as $entry) {
            // titles can already contain HTML entities, keep them as they are
            $title = htmlspecialchars((string) $entry->getTitle(), \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5, 'UTF-8', false);

            $content .= $separator . $converter->convert('<h1>' . $title . '</h1>' . $entry->getContent());
            $separator = "\n\n";
        }

        return new Response(
            $content,
            200,
            [
                'Content-type' => 'text/markdown',
                'Content-Disposition' => 'attachment; filename="' . $this->getSanitizedFilename() . '.md"',
                'Content-Transfer-Encoding' => 'UTF-8',
            ],
        );
    }

    /**
     * Return a Serializer object for producing processes that need it (JSON & XML).
     *
     * @return string
     */
    private function prepareSerializingContent(string $format)
    {
        $serializer = SerializerBuilder::create()->build();

        return $serializer->serialize(
            $this->entries,
            $format,
            SerializationContext::create()->setGroups(['entries_for_user']),
        );
    }

    /**
     * Return a kind of footer / information for the epub.
     *
     * @param string $type Generator of the export, can be: tdpdf, PHPePub, PHPMobi
     *
     * @return string
     */
    private function getExportInformation(string $type)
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
    private function escapeXml(?string $value): string
    {
        return htmlspecialchars($value ?? '', \ENT_XML1 | \ENT_COMPAT, 'UTF-8', false);
    }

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
            return [
                'content' => file_get_contents($localImage['path']),
                'extension' => $localImage['extension'],
                'mimetype' => $localImage['mimetype'],
            ];
        }

        return $this->downloadImages->fetchImage($previewPicture);
    }
}
