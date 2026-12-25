<?php

namespace Wallabag\Helper;

use Graby\Graby;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Validator\Constraints\Locale as LocaleConstraint;
use Symfony\Component\Validator\Constraints\Url as UrlConstraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Wallabag\Entity\Entry;
use Wallabag\Tools\Utils;

/**
 * This kind of proxy class takes care of getting the content from an url
 * and updates the entry with what it found.
 */
class ContentProxy
{
    private const FETCHING_ERROR_DESCRIPTION_PREFIX = '<p><i>But we found a short description: </i></p>';

    protected $mimeTypes;

    protected $eventDispatcher;

    public function __construct(
        protected Graby $graby,
        protected RuleBasedTagger $tagger,
        protected RuleBasedIgnoreOriginProcessor $ignoreOriginProcessor,
        protected ValidatorInterface $validator,
        protected LoggerInterface $logger,
        protected $fetchingErrorMessage,
        protected $storeArticleHeaders = false,
    ) {
        $this->mimeTypes = new MimeTypes();
    }

    /**
     * Update entry using either fetched or provided content.
     *
     * @param Entry  $entry                Entry to update
     * @param string $url                  Url of the content
     * @param array  $content              Array with content provided for import with AT LEAST keys title, html, url to skip the fetchContent from the url
     * @param bool   $disableContentUpdate Whether to skip trying to fetch content using Graby
     */
    public function updateEntry(Entry $entry, $url, array $content = [], $disableContentUpdate = false): void
    {
        // Graby retains prefetched HTML, so keep it local to this entry.
        $graby = clone $this->graby;
        $graby->toggleImgNoReferrer(true);
        $suppliedHtml = trim($content['html'] ?? '');
        $isFetchingError = $suppliedHtml === trim($this->fetchingErrorMessage)
            || str_starts_with($suppliedHtml, ltrim($this->fetchingErrorMessage) . self::FETCHING_ERROR_DESCRIPTION_PREFIX);

        if ('' !== $suppliedHtml && !$isFetchingError) {
            // When the caller disables content update (e.g. the API PATCH
            // endpoint), the supplied HTML is the content they chose: only
            // sanitize it and rewrite relative URLs, do not run it through
            // Graby's article extractor, which would drop sections that do
            // not score as the main content.
            $content['html'] = $disableContentUpdate
                ? $this->sanitizeSuppliedHtml($content['html'], $url)
                : $graby->cleanupHtml($content['html'], $url);
        } else {
            unset($content['html']);
        }

        if (!empty($content['html'])) {
            $graby->setContentAsPrefetched($suppliedHtml);
            $entry->setNotParsed(false);
        }

        if (false === $disableContentUpdate) {
            try {
                $fetchedContent = array_filter($graby->fetchContent($url), static function ($value, $key) {
                    if ('html' === $key) {
                        return true;
                    }

                    return $value;
                }, \ARRAY_FILTER_USE_BOTH);
            } catch (\Exception $e) {
                $this->logger->warning('Error while fetching entry content.', [
                    'exception_type' => $e::class,
                ]);
                $fetchedContent = null;
            }

            // Keep caller data when Graby reports a fetching error.
            if (null !== $fetchedContent && (empty($content) || ($fetchedContent['html'] ?? null) !== $this->fetchingErrorMessage)) {
                $title = $content['title'] ?? $fetchedContent['title'] ?? null;

                if ($title) {
                    $fetchedContent['title'] = $this->sanitizeContentTitle(
                        $title,
                        $fetchedContent['headers']['content-type'] ?? '',
                    );
                }

                $content = array_merge($fetchedContent, array_filter($content));
            }
        }

        // be sure to keep the url in case of error
        // so we'll be able to refetch it in the future
        $content['url'] = !empty($content['url']) ? $content['url'] : $url;

        // In one case (at least in tests), url is empty here
        // so we set it using $url provided in the updateEntry call.
        // Not sure what are the other possible cases where this property is empty
        if (empty($entry->getUrl()) && !empty($url)) {
            $entry->setUrl($url);
        }

        $entry->setGivenUrl($url);

        $this->stockEntry($entry, $content);
    }

    /**
     * Use a Symfony validator to ensure the language is well formatted.
     *
     * @param string $value Language to validate and save
     */
    public function updateLanguage(Entry $entry, $value): void
    {
        // some lang are defined as fr-FR, es-ES.
        // replacing - by _ might increase language support
        $value = str_replace('-', '_', $value);

        $errors = $this->validator->validate(
            $value,
            new LocaleConstraint([
                'canonicalize' => true,
            ]),
        );

        if (0 === \count($errors)) {
            $entry->setLanguage($value);

            return;
        }

        foreach ($errors as $error) {
            $this->logger->warning('Language validation failed. ' . $error->getMessage());
        }
    }

    /**
     * Use a Symfony validator to ensure the preview picture is a real url.
     *
     * @param string $value URL to validate and save
     */
    public function updatePreviewPicture(Entry $entry, $value): void
    {
        $errors = $this->validator->validate(
            $value,
            new UrlConstraint(),
        );

        if (0 === \count($errors)) {
            $entry->setPreviewPicture($value);

            return;
        }

        foreach ($errors as $error) {
            $this->logger->warning('PreviewPicture validation failed. ' . $error->getMessage());
        }
    }

    /**
     * Update date.
     *
     * @param string $value Date to validate and save
     */
    public function updatePublishedAt(Entry $entry, $value): void
    {
        $date = $value;

        // is it a timestamp?
        if (false !== filter_var($date, \FILTER_VALIDATE_INT)) {
            $date = '@' . $date;
        }

        try {
            // (it's inside the try/catch in case of fail to be parse time string)
            $date = new \DateTime($date);

            $entry->setPublishedAt($date);
        } catch (\Exception $e) {
            $this->logger->warning('Error while defining date', [
                'e' => $e,
                'url' => $entry->getUrl(),
                'date' => $value,
            ]);
        }
    }

    /**
     * Helper to extract and save host from entry url.
     */
    public function setEntryDomainName(Entry $entry): void
    {
        $domainName = parse_url($entry->getUrl(), \PHP_URL_HOST);

        if (false !== $domainName) {
            $entry->setDomainName($domainName);
        }
    }

    /**
     * Helper to set a default title using:
     * - url basename, if applicable
     * - hostname.
     */
    public function setDefaultEntryTitle(Entry $entry): void
    {
        $url = parse_url($entry->getUrl());
        $path = pathinfo($url['path'] ?? '', \PATHINFO_BASENAME);

        if (empty($path)) {
            $path = $url['host'];
        }

        $entry->setTitle($path);
    }

    /**
     * Try to sanitize the title of the fetched content from wrong character encodings and invalid UTF-8 character.
     *
     * @param string $title
     * @param string $contentType
     *
     * @return string
     */
    private function sanitizeContentTitle($title, $contentType)
    {
        if ('application/pdf' === $contentType) {
            $title = $this->convertPdfEncodingToUTF8($title);
        }

        return $this->sanitizeUTF8Text($title);
    }

    /**
     * If the title from the fetched content comes from a PDF, then its very possible that the character encoding is not
     * UTF-8. This methods tries to identify the character encoding and translate the title to UTF-8.
     *
     * @return string (maybe contains invalid UTF-8 character)
     */
    private function convertPdfEncodingToUTF8($title)
    {
        // first try UTF-8 because its easier to detect its present/absence
        foreach (['UTF-8', 'UTF-16BE', 'WINDOWS-1252'] as $encoding) {
            if (mb_check_encoding($title, $encoding)) {
                return mb_convert_encoding($title, 'UTF-8', $encoding);
            }
        }

        return $title;
    }

    /**
     * Remove invalid UTF-8 characters from the given string.
     *
     * @param string $rawText
     *
     * @return string
     */
    private function sanitizeUTF8Text($rawText)
    {
        if (mb_check_encoding($rawText, 'UTF-8')) {
            return $rawText;
        }

        mb_substitute_character('none');

        return mb_convert_encoding($rawText, 'UTF-8', 'UTF-8');
    }

    /**
     * Stock entry with fetched or imported content.
     * Will fall back to OpenGraph data if available.
     *
     * @param Entry                $entry   Entry to stock
     * @param array<string, mixed> $content Array with at least title, url & html
     */
    private function stockEntry(Entry $entry, array $content): void
    {
        $this->updateOriginUrl($entry, $content['url']);

        $this->setEntryDomainName($entry);

        if (!empty($content['title'])) {
            $entry->setTitle($content['title']);
        }

        if (empty($content['html']) || $this->fetchingErrorMessage === $content['html']) {
            $content['html'] = $this->fetchingErrorMessage;
            $entry->setNotParsed(true);

            if (!empty($content['description'])) {
                $content['html'] .= self::FETCHING_ERROR_DESCRIPTION_PREFIX . $content['description'];
            }
        }

        $entry->setContent($content['html']);
        $entry->setReadingTime(Utils::getReadingTime($content['html']));

        if (!empty($content['status'])) {
            $entry->setHttpStatus($content['status']);
        }

        if (!empty($content['authors']) && \is_array($content['authors'])) {
            $entry->setPublishedBy($content['authors']);
        }

        if (!empty($content['headers'])) {
            $entry->setHeaders($content['headers']);
        }

        if (!empty($content['date'])) {
            $this->updatePublishedAt($entry, $content['date']);
        }

        if (!empty($content['language'])) {
            $this->updateLanguage($entry, $content['language']);
        }

        $previewPictureUrl = '';

        if (!empty($content['image'])) {
            $previewPictureUrl = $content['image'];
        }

        // if content is an image, define it as a preview too
        if (!empty($content['headers']['content-type']) && \in_array(current($this->mimeTypes->getExtensions($content['headers']['content-type'])), ['jpeg', 'jpg', 'gif', 'png'], true)) {
            $previewPictureUrl = $content['url'];
        } elseif (empty($previewPictureUrl)) {
            $this->logger->debug('Extracting images from content to provide a default preview picture');
            $imagesUrls = DownloadImages::extractImagesUrlsFromHtml($content['html']);
            $this->logger->debug(\count($imagesUrls) . ' pictures found');

            if (!empty($imagesUrls)) {
                $previewPictureUrl = $imagesUrls[0];
            }
        }

        if (!empty($content['headers']['content-type'])) {
            $entry->setMimetype($content['headers']['content-type']);
        }

        if (!empty($previewPictureUrl)) {
            $this->updatePreviewPicture($entry, $previewPictureUrl);
        }

        try {
            $this->tagger->tag($entry);
        } catch (\Exception $e) {
            $this->logger->error('Error while trying to automatically tag an entry.', [
                'entry_url' => $content['url'],
                'error_msg' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Update the origin_url field when a redirection occurs
     * This field is set if it is empty and new url does not match ignore list.
     *
     * @param string $url
     */
    private function updateOriginUrl(Entry $entry, $url)
    {
        if (empty($url) || $entry->getUrl() === $url) {
            return false;
        }

        $parsed_entry_url = parse_url($entry->getUrl());
        $parsed_content_url = parse_url($url);

        /**
         * The following part computes the list of part changes between two
         * parse_url arrays.
         *
         * As array_diff_assoc only computes changes to go from the left array
         * to the right one, we make two different arrays to have both
         * directions. We merge these two arrays and sort keys before passing
         * the result to the switch.
         *
         * The resulting array gives us all changing parts between the two
         * urls: scheme, host, path, query and/or fragment.
         */
        $diff_ec = array_diff_assoc($parsed_entry_url, $parsed_content_url);
        $diff_ce = array_diff_assoc($parsed_content_url, $parsed_entry_url);

        $diff = array_merge($diff_ec, $diff_ce);
        $diff_keys = array_keys($diff);
        sort($diff_keys);

        if ($this->ignoreOriginProcessor->process($entry)) {
            $entry->setUrl($url);

            return false;
        }

        /**
         * This switch case lets us apply different behaviors according to
         * changing parts of urls.
         *
         * As $diff_keys is an array, we provide arrays as cases. ['path'] means
         * 'only the path is different between the two urls' whereas
         * ['fragment', 'query'] means 'only fragment and query string parts are
         * different between the two urls'.
         *
         * Note that values in $diff_keys are sorted.
         */
        switch ($diff_keys) {
            case ['path']:
                if (($parsed_entry_url['path'] . '/' === $parsed_content_url['path']) // diff is trailing slash, we only replace the url of the entry
                    || ($url === urldecode($entry->getUrl()))) { // we update entry url if new url is a decoded version of it, see EntryRepository#findByUrlAndUserId
                    $entry->setUrl($url);
                }
                break;
            case ['scheme']:
                $entry->setUrl($url);
                break;
            case ['fragment']:
                // noop
                break;
            default:
                if (empty($entry->getOriginUrl())) {
                    $entry->setOriginUrl($entry->getUrl());
                }
                $entry->setUrl($url);
                break;
        }
    }

    /**
     * Sanitize caller-supplied HTML without re-extracting it: rewrite
     * relative URLs against the entry URL, keep images from leaking the
     * referrer, then apply the same XSS filtering Graby applies to
     * extracted content (htmLawed, already pulled in by Graby).
     */
    private function sanitizeSuppliedHtml(string $html, $url): string
    {
        $document = new \DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);

        $body = $document->getElementsByTagName('body')->item(0);
        if (null !== $body) {
            foreach (['a' => 'href', 'img' => 'src', 'iframe' => 'src'] as $tag => $attr) {
                foreach ($body->getElementsByTagName($tag) as $element) {
                    if ($element->hasAttribute($attr)) {
                        $element->setAttribute($attr, $this->resolveUrl((string) $url, trim($element->getAttribute($attr))));
                    }
                }
            }

            foreach ($body->getElementsByTagName('img') as $image) {
                $image->setAttribute('referrerpolicy', 'no-referrer');
            }

            $html = '';
            foreach ($body->childNodes as $node) {
                $html .= $document->saveXML($node);
            }
        }

        $html = htmLawed($html, [
            'safe' => 1,
            // Keep iframe, but remove meta, style and link elements.
            'elements' => '*+iframe-meta-style-link',
            'deny_attribute' => 'style,srcdoc',
            'comment' => 1,
            'cdata' => 1,
        ]);

        return trim(mb_scrub($html, 'UTF-8'));
    }

    private function resolveUrl(string $base, string $reference): string
    {
        if ('' === $reference || str_starts_with($reference, '#')
            || 1 === preg_match('#^[a-z][a-z0-9+.-]*:#i', $reference)) {
            return $reference;
        }

        $baseParts = parse_url($base);
        if (false === $baseParts || empty($baseParts['scheme']) || empty($baseParts['host'])) {
            return $reference;
        }

        $origin = $baseParts['scheme'] . '://' . $baseParts['host']
            . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');

        if (str_starts_with($reference, '//')) {
            return $baseParts['scheme'] . ':' . $reference;
        }

        $referenceParts = parse_url($reference);
        if (false === $referenceParts) {
            return $reference;
        }

        $path = $referenceParts['path'] ?? '';
        if ('' === $path) {
            $path = $baseParts['path'] ?? '/';
        } elseif (!str_starts_with($path, '/')) {
            $basePath = $baseParts['path'] ?? '/';
            $path = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $path;
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                array_pop($segments);
            } elseif ('.' !== $segment && '' !== $segment) {
                $segments[] = $segment;
            }
        }
        $resolved = $origin . '/' . implode('/', $segments);
        if (str_ends_with($path, '/') && !str_ends_with($resolved, '/')) {
            $resolved .= '/';
        }
        if (isset($referenceParts['query'])) {
            $resolved .= '?' . $referenceParts['query'];
        }
        if (isset($referenceParts['fragment'])) {
            $resolved .= '#' . $referenceParts['fragment'];
        }

        return $resolved;
    }
}
