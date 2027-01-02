<?php

namespace Wallabag\Import;

class ShaarliImport extends HtmlImport
{
    protected $filepath;

    public function getName(): string
    {
        return 'Shaarli';
    }

    public function getUrl(): string
    {
        return 'import_shaarli';
    }

    public function getDescription(): string
    {
        return 'import.shaarli.description';
    }

    public function validateEntry(array $importedEntry): bool
    {
        return !empty($importedEntry['url']);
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
