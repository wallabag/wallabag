<?php

namespace Wallabag\Consumer;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Wallabag\Import\OpmlImport;
use Wallabag\Repository\UserRepository;

abstract class AbstractOpmlConsumer
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $userRepository,
        private readonly OpmlImport $opmlImport,
        private ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?: new NullLogger();
    }

    protected function handleMessage(string $body): bool
    {
        $payload = json_decode($body, true);

        if (!\is_array($payload) || !isset($payload['userId'], $payload['url']) || !\is_string($payload['url'])) {
            $this->logger->warning('Invalid OPML queue payload', ['body' => $body]);

            return true;
        }

        $user = $this->userRepository->find($payload['userId']);

        if (null === $user) {
            $this->logger->warning('Unable to retrieve user for OPML feed', ['payload' => $payload]);

            return true;
        }

        $url = $payload['url'];
        $title = isset($payload['title']) && \is_string($payload['title']) ? $payload['title'] : $url;
        $automatic = (bool) ($payload['automatic'] ?? false);

        try {
            $imported = $this->opmlImport->importSingleFeed($user, $url, $title, $automatic);

            if ($imported) {
                $this->logger->info('OPML feed subscription imported', ['url' => $url, 'userId' => $payload['userId']]);
            } else {
                $this->logger->info('OPML feed subscription skipped', ['url' => $url, 'userId' => $payload['userId']]);
            }

            $this->em->clear();
        } catch (\Throwable $e) {
            $this->logger->warning('Unable to import OPML feed subscription', ['payload' => $payload, 'exception' => $e]);

            return false;
        }

        return true;
    }
}
