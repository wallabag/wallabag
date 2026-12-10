<?php

namespace Wallabag\CoreBundle\Helper;

class EpubRemoteImages
{
    private $deadline;
    private $remainingAttempts;
    private $fileNames = [];

    public function __construct(?float $deadline = null, int $maxAttempts = EpubContentCleaner::MAX_REMOTE_IMAGES)
    {
        $this->deadline = $deadline;
        $this->remainingAttempts = $maxAttempts;
    }

    public function has(string $url): bool
    {
        return \array_key_exists($url, $this->fileNames);
    }

    public function getFileName(string $url): ?string
    {
        return $this->fileNames[$url] ?? null;
    }

    public function canFetch(): bool
    {
        return 0 < $this->remainingAttempts && (null === $this->deadline || microtime(true) < $this->deadline);
    }

    public function add(string $url, ?string $fileName): void
    {
        --$this->remainingAttempts;
        $this->fileNames[$url] = $fileName;
    }
}
