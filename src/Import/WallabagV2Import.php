<?php

namespace Wallabag\Import;

class WallabagV2Import extends WallabagImport
{
    public function getName(): string
    {
        return 'wallabag v2';
    }

    public function getUrl(): string
    {
        return 'import_wallabag_v2';
    }

    public function getDescription(): string
    {
        return 'import.wallabag_v2.description';
    }

    protected function prepareEntry($entry = [])
    {
        return [
            'html' => $entry['content'],
            'headers' => [
                'content-type' => $entry['mimetype'],
            ],
            'is_archived' => $entry['is_archived'] || $this->markAsRead,
            'is_starred' => (bool) $entry['is_starred'],
        ] + $entry;
    }

    protected function setEntryAsRead(array $importedEntry): array
    {
        $importedEntry['is_archived'] = 1;

        return $importedEntry;
    }
}
