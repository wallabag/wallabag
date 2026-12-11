<?php

namespace Wallabag\Helper;

use Craue\ConfigBundle\Util\Config;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class WebArchive
{
    public const AVAILABILITY_URL = 'https://archive.org/wayback/available';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function findSnapshot(string $url): ?string
    {
        if (!$this->config->get('webarchive_enabled') || null !== parse_url($url, \PHP_URL_USER)) {
            return null;
        }

        try {
            $snapshot = $this->httpClient->request('GET', self::AVAILABILITY_URL, [
                'query' => ['url' => $url],
                'timeout' => 5,
            ])->toArray()['archived_snapshots']['closest'] ?? null;
        } catch (\Throwable $e) {
            $this->logger->warning('Unable to query the Wayback Machine.', [
                'exception_type' => $e::class,
            ]);

            return null;
        }

        if (empty($snapshot['url']) || '200' !== ($snapshot['status'] ?? null)) {
            return null;
        }

        return preg_replace('#^http://#', 'https://', $snapshot['url']);
    }
}
