<?php

namespace Wallabag\ImportBundle\Import;

use Masterminds\HTML5;

class ShaarliImport extends HtmlImport
{
    protected $filepath;

    /**
     * {@inheritdoc}
     */
    public function getName()
    {
        return 'Shaarli';
    }

    /**
     * {@inheritdoc}
     */
    public function getUrl()
    {
        return 'import_shaarli';
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription()
    {
        return 'import.shaarli.description';
    }

    /**
     * {@inheritdoc}
     */
    public function validateEntry(array $importedEntry)
    {
        if (empty($importedEntry['url'])) {
            return false;
        }

        return true;
    }

    /**
     * The <DT> tags of the export are never closed: libxml nests them and stops reading the file after 256 levels.
     */
    protected function loadDocument(): \DOMDocument
    {
        return (new HTML5())->loadHTMLFile($this->filepath);
    }

    /**
     * {@inheritdoc}
     */
    protected function prepareEntry(array $entry = [])
    {
        $data = [
            'title' => '',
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
