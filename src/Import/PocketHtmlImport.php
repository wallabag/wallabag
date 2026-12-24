<?php

namespace Wallabag\Import;

use Symfony\Component\DomCrawler\Crawler;

class PocketHtmlImport extends HtmlImport
{
    protected $filepath;

    public function getName(): string
    {
        return 'Pocket HTML';
    }

    public function getUrl(): string
    {
        return 'import_pocket_html';
    }

    public function getDescription(): string
    {
        return 'import.pocket_html.description';
    }

    public function validateEntry(array $importedEntry): bool
    {
        return !empty($importedEntry['url']);
    }

    public function import(): bool
    {
        if (!$this->user) {
            $this->logger->error('Pocket HTML Import: user is not defined');

            return false;
        }

        if (!file_exists($this->filepath) || !is_readable($this->filepath)) {
            $this->logger->error('Pocket HTML Import: unable to read file', [
                'filepath' => $this->filepath,
            ]);

            return false;
        }

        $crawler = new Crawler(file_get_contents($this->filepath));

        $hrefs = $crawler->filterXPath('//a');

        if (0 === $hrefs->count()) {
            $this->logger->error('Pocket HTML: no entries in imported file');

            return false;
        }

        $entries = $hrefs->each(static fn (Crawler $node): array => [
            'url' => $node->attr('href'),
            'title' => trim($node->text()),
            'tags' => $node->attr('tags'),
            'created_at' => $node->attr('time_added'),
        ]);

        if ($this->producer) {
            $this->parseEntriesForProducer($entries);

            return true;
        }

        $this->parseEntries($entries);

        return true;
    }

    protected function prepareEntry(array $entry = []): array
    {
        $data = [
            'title' => $entry['title'] ?? '',
            'html' => false,
            'url' => $entry['url'],
            'is_archived' => (int) $this->markAsRead,
            'is_starred' => false,
            'tags' => '',
            'created_at' => $entry['created_at'],
        ];

        if (\array_key_exists('tags', $entry) && '' !== $entry['tags']) {
            $data['tags'] = $entry['tags'];
        }

        return $data;
    }
}
