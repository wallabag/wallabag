<?php

namespace Wallabag\Helper;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Wallabag\Controller\EntryController;

class EntriesList
{
    public const QUERY_PARAMETER = 'list';

    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public static function sanitize(mixed $url): ?string
    {
        if (!\is_string($url) || 1 !== preg_match('#^/(?![/\\\\])\S*$#', $url)) {
            return null;
        }

        return $url;
    }

    public static function fromRequest(Request $request): ?string
    {
        return self::sanitize($request->query->all()[self::QUERY_PARAMETER] ?? null);
    }

    public function getFromQuery(): ?string
    {
        $request = $this->requestStack->getMainRequest();

        return null === $request ? null : self::fromRequest($request);
    }

    public function getLast(): ?string
    {
        $list = $this->getFromQuery();

        if (null !== $list) {
            return $list;
        }

        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession()) {
            return null;
        }

        return self::sanitize($request->getSession()->get(EntryController::LAST_ENTRIES_LIST_SESSION_KEY));
    }
}
