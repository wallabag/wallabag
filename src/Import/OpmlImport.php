<?php

namespace Wallabag\Import;

use Doctrine\ORM\EntityManagerInterface;
use OldSound\RabbitMqBundle\RabbitMq\ProducerInterface;
use Wallabag\Entity\FeedUrl;
use Wallabag\Entity\User;
use Wallabag\Helper\FeedFetcher;
use Wallabag\Helper\FeedUrlValidator;
use Wallabag\Repository\FeedUrlRepository;

class OpmlImport
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FeedFetcher $fetcher,
        private readonly FeedUrlRepository $feedUrlRepository,
    ) {
    }

    /**
     * @return array{imported: int, queued: int, skipped: int, invalid: int, fetch_errors: int}
     */
    public function import(User $user, string $content, bool $automatic, ?ProducerInterface $producer = null): array
    {
        $outlines = $this->parse($content);

        $existingUrls = [];

        foreach ($this->feedUrlRepository->findBy(['user' => $user]) as $existingFeed) {
            $existingUrls[$existingFeed->getUrl()] = true;
        }

        $summary = [
            'imported' => 0,
            'queued' => 0,
            'skipped' => 0,
            'invalid' => 0,
            'fetch_errors' => 0,
        ];
        $seenUrls = [];

        foreach ($outlines as $outline) {
            $url = $outline['url'];

            if (!FeedUrlValidator::isValid($url)) {
                ++$summary['invalid'];
                continue;
            }

            if (isset($seenUrls[$url]) || isset($existingUrls[$url])) {
                ++$summary['skipped'];
                continue;
            }
            $seenUrls[$url] = true;

            if (null !== $producer) {
                $producer->publish(json_encode([
                    'userId' => $user->getId(),
                    'url' => $url,
                    'title' => $outline['title'],
                    'automatic' => $automatic,
                ], \JSON_THROW_ON_ERROR));
                ++$summary['queued'];
                continue;
            }

            $fetchFailed = false;

            if ($this->importSingleFeed($user, $url, $outline['title'], $automatic, $fetchFailed)) {
                ++$summary['imported'];

                if ($fetchFailed) {
                    ++$summary['fetch_errors'];
                }
            } else {
                ++$summary['skipped'];
            }
        }

        return $summary;
    }

    public function importSingleFeed(
        User $user,
        string $url,
        string $title,
        bool $automatic,
        ?bool &$fetchFailed = null,
    ): bool {
        $fetchFailed = false;

        if (!FeedUrlValidator::isValid($url)) {
            return false;
        }

        if (null !== $this->feedUrlRepository->findOneBy(['user' => $user, 'url' => $url])) {
            return false;
        }

        $resolvedTitle = '' !== trim($title) ? trim($title) : $url;

        $feed = (new FeedUrl($user))
            ->setTitle($resolvedTitle)
            ->setUrl($url)
            ->setAutomatic($automatic);

        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        try {
            $this->fetcher->fetch($feed);
        } catch (\Throwable) {
            $fetchFailed = true;
        }

        return true;
    }

    /**
     * @return list<array{url: string, title: string}>
     */
    private function parse(string $content): array
    {
        $trimmed = trim($content);

        if ('' === $trimmed) {
            throw new \InvalidArgumentException('The uploaded OPML file is empty.');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();

        try {
            if (!$document->loadXML($trimmed, \LIBXML_NONET)) {
                throw new \InvalidArgumentException('The uploaded file is not valid OPML XML.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$document->documentElement instanceof \DOMElement || 'opml' !== strtolower($document->documentElement->tagName)) {
            throw new \InvalidArgumentException('The uploaded XML is not an OPML document.');
        }

        $feeds = [];

        foreach ($document->getElementsByTagName('outline') as $outline) {
            $url = trim($outline->getAttribute('xmlUrl'));

            if ('' === $url) {
                continue;
            }

            $title = trim($outline->getAttribute('title'));

            if ('' === $title) {
                $title = trim($outline->getAttribute('text'));
            }

            if ('' === $title) {
                $title = $url;
            }

            $feeds[] = [
                'url' => $url,
                'title' => $title,
            ];
        }

        return $feeds;
    }
}
