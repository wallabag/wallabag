<?php

namespace Wallabag\Import;

class FirefoxImport extends BrowserImport
{
    protected $filepath;

    public function getName(): string
    {
        return 'Firefox';
    }

    public function getUrl(): string
    {
        return 'import_firefox';
    }

    public function getDescription(): string
    {
        return 'import.firefox.description';
    }

    public function validateEntry(array $importedEntry): bool
    {
        return !empty($importedEntry['uri']);
    }

    protected function prepareEntry(array $entry = []): array
    {
        $data = [
            'title' => $entry['title'],
            'html' => false,
            'url' => $entry['uri'],
            'is_archived' => (int) ($this->markAsRead || ($entry['is_archived'] ?? false)),
            'is_starred' => false,
            'tags' => '',
            'created_at' => substr((string) $entry['dateAdded'], 0, 10),
        ];

        if (\array_key_exists('tags', $entry) && '' !== $entry['tags']) {
            $data['tags'] = $entry['tags'];
        }

        return $data;
    }
}
