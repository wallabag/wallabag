<?php

namespace Wallabag\ImportBundle\Import;

use Wallabag\CoreBundle\Entity\Entry;

abstract class WallabagImport extends AbstractImport
{
    protected $filepath;
    // untitled in all languages from v1
    protected $untitled = [
        'Untitled',
        'Sans titre',
        'podle nadpisu',
        'Sin título',
        'با عنوان',
        'per titolo',
        'Sem título',
        'Без названия',
        'po naslovu',
        'Без назви',
        'No title found',
        '',
    ];

    /**
     * {@inheritdoc}
     */
    abstract public function getName();

    /**
     * {@inheritdoc}
     */
    abstract public function getUrl();

    /**
     * {@inheritdoc}
     */
    abstract public function getDescription();

    /**
     * {@inheritdoc}
     */
    public function import()
    {
        if (!$this->user) {
            $this->logger->error('WallabagImport: user is not defined');

            return false;
        }

        if (!file_exists($this->filepath) || !is_readable($this->filepath)) {
            $this->logger->error('WallabagImport: unable to read file', ['filepath' => $this->filepath]);

            return false;
        }

        $data = json_decode(file_get_contents($this->filepath), true);

        if (empty($data)) {
            $this->logger->error('WallabagImport: no entries in imported file');

            return false;
        }

        if ($this->producer) {
            $this->parseEntriesForProducer($data);

            return true;
        }

        $this->parseEntries($data);

        return true;
    }

    /**
     * Set file path to the json file.
     *
     * @param string $filepath
     */
    public function setFilepath($filepath)
    {
        $this->filepath = $filepath;

        return $this;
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
     * {@inheritdoc}
     */
    public function parseEntry(array $importedEntry)
    {
        $existingEntry = $this->em
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($importedEntry['url'], $this->user->getId());

        if (false !== $existingEntry) {
            ++$this->skippedEntries;

            return;
        }

        $data = $this->prepareEntry($importedEntry);

        $entry = new Entry($this->user);
        $entry->setUrl($data['url']);
        $entry->setTitle($data['title']);

        if ($this->isHttpUrl($data['origin_url'] ?? null)) {
            $entry->setOriginUrl($data['origin_url']);
        }

        // update entry with content (in case fetching failed, the given entry will be return)
        $this->fetchContent($entry, $data['url'], $data);

        // fetchContent() doesn't save them when the content can't be refreshed
        if (!empty($data['authors']) && \is_array($data['authors'])) {
            $entry->setPublishedBy($data['authors']);
        }

        $publishedAt = $this->createDate($data['date'] ?? null);
        if (null !== $publishedAt) {
            $entry->setPublishedAt($publishedAt);
        }

        if (\array_key_exists('tags', $data)) {
            $this->tagsAssigner->assignTagsToEntry(
                $entry,
                $data['tags'],
                $this->em->getUnitOfWork()->getScheduledEntityInsertions()
            );
        }

        if (isset($importedEntry['preview_picture'])) {
            $entry->setPreviewPicture($importedEntry['preview_picture']);
        }

        $entry->updateArchived($data['is_archived']);
        $entry->updateStar($data['is_starred']);

        // without a valid date, keep the date of the import
        $archivedAt = $this->createDate($data['archived_at'] ?? null);
        if ($entry->isArchived() && null !== $archivedAt) {
            $entry->setArchivedAt($archivedAt);
        }

        $starredAt = $this->createDate($data['starred_at'] ?? null);
        if ($entry->isStarred() && null !== $starredAt) {
            $entry->setStarredAt($starredAt);
        }

        $createdAt = $this->createDate($data['created_at'] ?? null);
        if (null !== $createdAt) {
            $entry->setCreatedAt($createdAt);
        }

        $this->persistImportedEntry($entry);
        ++$this->importedEntries;

        return $entry;
    }

    /**
     * This should return a cleaned array for a given entry to be given to `updateEntry`.
     *
     * @param array $entry Data from the imported file
     *
     * @return array
     */
    abstract protected function prepareEntry($entry = []);

    /**
     * The origin url is displayed as a link, so only keep http and https urls.
     */
    private function isHttpUrl($url): bool
    {
        if (!\is_string($url)) {
            return false;
        }

        $parts = parse_url($url);

        return isset($parts['scheme'], $parts['host']) && \in_array(strtolower($parts['scheme']), ['http', 'https'], true);
    }

    /**
     * The dates are stored without a timezone, so convert them to the one they are read with.
     *
     * @return \DateTime|null null when the date is missing or invalid
     */
    private function createDate($date): ?\DateTime
    {
        if (empty($date) || !\is_string($date)) {
            return null;
        }

        try {
            return (new \DateTime($date))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception $e) {
            $this->logger->warning('Invalid date in the imported entry.', ['date' => $date]);

            return null;
        }
    }
}
