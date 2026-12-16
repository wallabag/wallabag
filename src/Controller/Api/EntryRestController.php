<?php

namespace Wallabag\Controller\Api;

use Hateoas\Configuration\Route as HateoasRoute;
use Hateoas\Representation\Factory\PagerfantaFactory;
use Nelmio\ApiDocBundle\Annotation\Operation;
use OpenApi\Annotations as OA;
use Pagerfanta\Pagerfanta;
use Psr\Log\LoggerInterface;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\IsGranted;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Wallabag\Entity\Entry;
use Wallabag\Entity\Tag;
use Wallabag\Event\EntryDeletedEvent;
use Wallabag\Event\EntrySavedEvent;
use Wallabag\Helper\ContentProxy;
use Wallabag\Helper\EntriesExport;
use Wallabag\Helper\TagsAssigner;
use Wallabag\Helper\UrlHasher;
use Wallabag\Repository\EntryRepository;
use Wallabag\Repository\TagRepository;

class EntryRestController extends WallabagRestController
{
    /**
     * Check if an entry exist by url.
     * Return ID if entry(ies) exist (and if you give the return_id parameter).
     * Otherwise it returns false.
     *
     * @todo Remove that `return_id` in the next major release
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Check if an entry exist by url.",
     *     @OA\Parameter(
     *         name="return_id",
     *         in="query",
     *         description="Set 1 if you want to retrieve ID in case entry(ies) exists, 0 by default",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="url",
     *         in="query",
     *         description="DEPRECATED, use hashed_url instead. An url",
     *         required=true,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="urls",
     *         in="query",
     *         description="DEPRECATED, use hashed_urls instead. An array of urls (?urls[]=http...&urls[]=http...)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="hashed_url",
     *         in="query",
     *         description="Hashed url using SHA1 to check if it exists. A hashed url",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="hashed_urls",
     *         in="query",
     *         description="An array of hashed urls using SHA1 to check if they exist. An array of hashed urls (?hashed_urls[]=xxx...&hashed_urls[]=xxx...)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/exists.{_format}', name: 'api_get_entries_exists', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[IsGranted('LIST_ENTRIES')]
    public function getEntriesExistsAction(Request $request, EntryRepository $entryRepository)
    {
        $returnId = (null === $request->query->get('return_id')) ? false : (bool) $request->query->get('return_id');

        $hashedUrls = $request->query->all('hashed_urls');
        $hashedUrl = $request->query->get('hashed_url', '');

        if (!empty($hashedUrl)) {
            $hashedUrls[] = $hashedUrl;
        }

        $urls = $request->query->all('urls');
        $url = $request->query->get('url', '');

        if (!empty($url)) {
            $urls[] = $url;
        }

        $urlHashMap = [];

        foreach ($urls as $urlToHash) {
            $urlHash = UrlHasher::hashUrl($urlToHash);
            $hashedUrls[] = $urlHash;
            $urlHashMap[$urlHash] = $urlToHash;
        }

        if (empty($hashedUrls)) {
            throw $this->createAccessDeniedException('URL is empty?, logged user id: ' . $this->getUser()->getId());
        }

        $results = array_fill_keys($hashedUrls, null);
        $res = $entryRepository->findByUserIdAndBatchHashedUrls($this->getUser()->getId(), $hashedUrls);

        foreach ($res as $e) {
            $_hashedUrl = array_keys($hashedUrls, 'blah', true);

            if ([] !== array_keys($hashedUrls, $e['hashedUrl'], true)) {
                $_hashedUrl = $e['hashedUrl'];
            } elseif ([] !== array_keys($hashedUrls, $e['hashedGivenUrl'], true)) {
                $_hashedUrl = $e['hashedGivenUrl'];
            } else {
                continue;
            }
            $results[$_hashedUrl] = $e['id'];
        }

        if (false === $returnId) {
            $results = array_map(static fn ($v): bool => null !== $v, $results);
        }

        $results = $this->replaceUrlHashes($results, $urlHashMap);

        if (!empty($url) || !empty($hashedUrl)) {
            $hu = array_keys($results)[0];

            return $this->sendResponse(['exists' => $results[$hu]]);
        }

        return $this->sendResponse($results);
    }

    /**
     * Retrieve all entries. It could be filtered by many options.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Retrieve all entries. It could be filtered by many options.",
     *     @OA\Parameter(
     *         name="archive",
     *         in="query",
     *         description="filter by archived status. all entries by default.",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="starred",
     *         in="query",
     *         description="filter by starred status. all entries by default",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="notParsed",
     *         in="query",
     *         description="filter by notParsed status. all entries by default",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="sort",
     *         in="query",
     *         description="sort entries by date.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"created", "updated", "archived"},
     *             default="created"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="order",
     *         in="query",
     *         description="order of sort.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"asc", "desc"},
     *             default="desc"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="what page you want.",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             default=1
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="perPage",
     *         in="query",
     *         description="results per page.",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             default=30
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="tags",
     *         in="query",
     *         description="a comma-seperated list of tags url encoded. Will returns entries that matches ALL tags.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             example="api,rest"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="since",
     *         in="query",
     *         description="The timestamp since when you want entries updated.",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             default=0
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="public",
     *         in="query",
     *         description="filter by entries with a public link. all entries by default",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="detail",
     *         in="query",
     *         description="include content field if 'full'. 'full' by default for backward compatibility.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"metadata", "full"},
     *             default="full"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="domain_name",
     *         in="query",
     *         description="filter entries with the given domain name",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             example="example.com",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="http_status",
     *         in="query",
     *         description="filter entries with matching http status code",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             minimum=100,
     *             maximum=527,
     *             example="200",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="annotations",
     *         in="query",
     *         description="filter entries with annotations. all entries by default",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries.{_format}', name: 'api_get_entries', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[IsGranted('LIST_ENTRIES')]
    public function getEntriesAction(Request $request, EntryRepository $entryRepository)
    {
        $isArchived = (null === $request->query->get('archive')) ? null : (bool) $request->query->get('archive');
        $isStarred = (null === $request->query->get('starred')) ? null : (bool) $request->query->get('starred');
        $isPublic = (null === $request->query->get('public')) ? null : (bool) $request->query->get('public');
        $isNotParsed = (null === $request->query->get('notParsed')) ? null : (bool) $request->query->get('notParsed');
        $sort = strtolower($request->query->get('sort', 'created'));
        $order = strtolower($request->query->get('order', 'desc'));
        $page = $request->query->getInt('page', 1);
        $perPage = $request->query->getInt('perPage', 30);
        $tags = \is_array($request->query->all()['tags'] ?? '') ? '' : (string) $request->query->get('tags', '');
        $since = $request->query->getInt('since');
        $detail = strtolower($request->query->get('detail', 'full'));
        $domainName = (null === $request->query->get('domain_name')) ? '' : (string) $request->query->get('domain_name');
        $httpStatus = (!\array_key_exists((int) $request->query->get('http_status'), Response::$statusTexts)) ? null : (int) $request->query->get('http_status');
        $hasAnnotations = (null === $request->query->get('annotations')) ? null : (bool) $request->query->get('annotations');

        try {
            /** @var Pagerfanta $pager */
            $pager = $entryRepository->findEntries(
                $this->getUser()->getId(),
                $isArchived,
                $isStarred,
                $isPublic,
                $sort,
                $order,
                $since,
                $tags,
                $detail,
                $domainName,
                $isNotParsed,
                $httpStatus,
                $hasAnnotations,
            );
        } catch (\Exception $e) {
            throw new BadRequestHttpException($e->getMessage());
        }

        $pager->setMaxPerPage($perPage);
        $pager->setCurrentPage($page);

        $entryRepository->preloadTagsAndAnnotations($pager->getCurrentPageResults());

        $pagerfantaFactory = new PagerfantaFactory('page', 'perPage');
        $paginatedCollection = $pagerfantaFactory->createRepresentation(
            $pager,
            new HateoasRoute(
                'api_get_entries',
                [
                    'archive' => $isArchived,
                    'starred' => $isStarred,
                    'public' => $isPublic,
                    'notParsed' => $isNotParsed,
                    'sort' => $sort,
                    'order' => $order,
                    'page' => $page,
                    'perPage' => $perPage,
                    'tags' => $tags,
                    'since' => $since,
                    'detail' => $detail,
                    'annotations' => $hasAnnotations,
                ],
                true,
            ),
        );

        return $this->sendResponse($paginatedCollection);
    }

    /**
     * Retrieve a single entry.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Retrieve a single entry.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="detail",
     *         in="query",
     *         description="include content field if 'full'. 'full' by default for backward compatibility.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"metadata", "full"},
     *             default="full"
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}.{_format}', name: 'api_get_entry', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[IsGranted('VIEW', subject: 'entry')]
    public function getEntryAction(Request $request, Entry $entry)
    {
        $detail = strtolower($request->query->get('detail', 'full'));

        if (!\in_array($detail, ['full', 'metadata'], true)) {
            throw new BadRequestHttpException('Detail "' . $detail . '" parameter is wrong, allowed: full or metadata');
        }

        if ('metadata' === $detail) {
            $entry = clone $entry;
            $entry->setContent(null);
        }

        return $this->sendResponse($entry);
    }

    /**
     * Retrieve a single entry as a predefined format.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Retrieve a single entry as a predefined format.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="_format",
     *         in="path",
     *         description="",
     *         required=true,
     *         @OA\Schema(
     *             type="string",
     *             enum={"xml", "json", "txt", "csv", "pdf", "epub"},
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="If-None-Match",
     *         in="header",
     *         description="Previously received ETag for an EPUB export. Ignored for other formats.",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful. EPUB exports support HEAD without generating the file.",
     *         @OA\Header(header="ETag", description="Weak validator for the saved article and EPUB export metadata; EPUB only.", @OA\Schema(type="string")),
     *         @OA\Header(header="Content-Length", description="Size of the generated EPUB in bytes; EPUB GET only.", @OA\Schema(type="integer"))
     *     ),
     *     @OA\Response(
     *         response="304",
     *         description="EPUB export metadata and content have not changed since the supplied ETag. No EPUB is generated."
     *     )
     * )
     *
     * @return Response
     */
    #[Route(path: '/api/entries/{entry}/export.{_format}', name: 'api_get_entry_export', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[IsGranted('VIEW', subject: 'entry')]
    public function getEntryExportAction(Entry $entry, Request $request, EntriesExport $entriesExport)
    {
        if ('epub' === $request->attributes->get('_format')) {
            return $entriesExport->exportEntryEpub($entry, $request);
        }

        return $entriesExport
            ->setEntries($entry)
            ->updateTitle('entry')
            ->updateAuthor('entry')
            ->exportAs($request->attributes->get('_format'));
    }

    /**
     * Handles an entries list and delete URL.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Handles an entries list and delete URL.",
     *     @OA\Parameter(
     *         name="urls",
     *         in="query",
     *         description="Urls (as an array) to delete. A JSON array of URL strings, e.g. [""https://wallabag.org/"", ""https://example.com/""]. It can also be sent in the request body.",
     *         required=true,
     *         @OA\Schema(type="string", example="[""https://wallabag.org/"", ""https://example.com/""]")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     ),
     *     @OA\Response(
     *         response="400",
     *         description="Returned when urls is invalid"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/list.{_format}', name: 'api_delete_entries_list', methods: ['DELETE'], defaults: ['_format' => 'json'])]
    #[IsGranted('DELETE_ENTRIES')]
    public function deleteEntriesListAction(Request $request, EntryRepository $entryRepository, EventDispatcherInterface $eventDispatcher)
    {
        $urls = $request->request->all()['urls'] ?? $request->query->get('urls', '[]');

        if (\is_string($urls)) {
            $urls = json_decode($urls);
        }

        if (!\is_array($urls)) {
            throw new BadRequestHttpException('urls must be a JSON array of non-empty strings');
        }

        foreach ($urls as $url) {
            if (!\is_string($url) || '' === trim($url)) {
                throw new BadRequestHttpException('urls must be a JSON array of non-empty strings');
            }
        }

        if (empty($urls)) {
            return $this->sendResponse([]);
        }

        $results = [];

        // handle multiple urls
        foreach ($urls as $key => $url) {
            $entry = $entryRepository->findByUrlAndUserId(
                $url,
                $this->getUser()->getId(),
            );

            $results[$key]['url'] = $url;

            if (false !== $entry && $this->authorizationChecker->isGranted('DELETE', $entry)) {
                // entry deleted, dispatch event about it!
                $eventDispatcher->dispatch(new EntryDeletedEvent($entry), EntryDeletedEvent::NAME);

                $this->entityManager->remove($entry);
                $this->entityManager->flush();
            }

            $results[$key]['entry'] = $entry instanceof Entry;
        }

        return $this->sendResponse($results);
    }

    /**
     * Handles an entries list and create URL.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Handles an entries list and create URL.",
     *     @OA\Parameter(
     *         name="urls",
     *         in="query",
     *         description="Urls (as an array) to create. A JSON array of URL strings, e.g. [""https://wallabag.org/"", ""https://example.com/""]. It can also be sent in the request body.",
     *         required=true,
     *         @OA\Schema(type="string", example="[""https://wallabag.org/"", ""https://example.com/""]")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     ),
     *     @OA\Response(
     *         response="400",
     *         description="Returned when urls is invalid or the API limit is reached"
     *     )
     * )
     *
     * @throws HttpException When limit is reached
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/lists.{_format}', name: 'api_post_entries_list', methods: ['POST'], defaults: ['_format' => 'json'])]
    #[IsGranted('CREATE_ENTRIES')]
    public function postEntriesListAction(Request $request, EntryRepository $entryRepository, EventDispatcherInterface $eventDispatcher, ContentProxy $contentProxy)
    {
        $urls = $request->request->all()['urls'] ?? $request->query->get('urls', '[]');

        if (\is_string($urls)) {
            $urls = json_decode($urls);
        }

        if (!\is_array($urls)) {
            throw new BadRequestHttpException('urls must be a JSON array of non-empty strings');
        }

        if (\count($urls) > $this->apiLimitMassActions) {
            throw new BadRequestHttpException('API limit reached');
        }

        foreach ($urls as $url) {
            if (!\is_string($url) || '' === trim($url)) {
                throw new BadRequestHttpException('urls must be a JSON array of non-empty strings');
            }
        }

        $results = [];

        if (empty($urls)) {
            return $this->sendResponse($results);
        }

        // handle multiple urls
        foreach ($urls as $key => $url) {
            $entry = $entryRepository->findByUrlAndUserId(
                $url,
                $this->getUser()->getId(),
            );

            $results[$key]['url'] = $url;

            if (false === $entry) {
                $entry = new Entry($this->getUser());

                $contentProxy->updateEntry($entry, $url);
            }

            $this->entityManager->persist($entry);
            $this->entityManager->flush();

            $results[$key]['entry'] = $entry->getId();

            // entry saved, dispatch event about it!
            $eventDispatcher->dispatch(new EntrySavedEvent($entry), EntrySavedEvent::NAME);
        }

        return $this->sendResponse($results);
    }

    /**
     * Create an entry.
     *
     * If you want to provide the HTML content (which means wallabag won't fetch it from the url), you must provide `content`, `title` & `url` fields **non-empty**.
     * Otherwise, content will be fetched as normal from the url and values will be overwritten.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Create an entry.",
     *     @OA\Parameter(
     *         name="url",
     *         in="query",
     *         description="Url for the entry.",
     *         required=true,
     *         @OA\Schema(
     *             type="string",
     *             example="http://www.test.com/article.html"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="title",
     *         in="query",
     *         description="Optional, we'll get the title from the page.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="tags",
     *         in="query",
     *         description="a comma-separated list of tags.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             example="tag1,tag2,tag3"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="archive",
     *         in="query",
     *         description="entry already archived",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="starred",
     *         in="query",
     *         description="entry already starred",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="content",
     *         in="query",
     *         description="Content of the entry",
     *         required=false,
     *         @OA\Schema(
     *             type="string"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="language",
     *         in="query",
     *         description="Language of the entry",
     *         required=false,
     *         @OA\Schema(
     *             type="string"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="preview_picture",
     *         in="query",
     *         description="Preview picture of the entry",
     *         required=false,
     *         @OA\Schema(
     *             type="string"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="published_at",
     *         in="query",
     *         description="Published date of the entry",
     *         required=false,
     *
     *         @OA\Schema(
     *             type="string",
     *             format="YYYY-MM-DDTHH:II:SS+TZ or a timestamp (integer)",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="authors",
     *         in="query",
     *         description="Authors of the entry",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             example="Name Firstname,author2,author3"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="public",
     *         in="query",
     *         description="will generate a public link for the entry",
     *         required=false,
     *         @OA\Schema(
     *             type="integer",
     *             enum={"1", "0"},
     *             default="0"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="origin_url",
     *         in="query",
     *         description="Origin url for the entry (from where you found it).",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             example="http://www.test.com/article.html"
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries.{_format}', name: 'api_post_entries', methods: ['POST'], defaults: ['_format' => 'json'])]
    #[IsGranted('CREATE_ENTRIES')]
    public function postEntriesAction(
        Request $request,
        EntryRepository $entryRepository,
        ContentProxy $contentProxy,
        LoggerInterface $logger,
        TagsAssigner $tagsAssigner,
        EventDispatcherInterface $eventDispatcher,
        ValidatorInterface $validator,
    ) {
        $url = $request->request->get('url');

        $entry = $entryRepository->findByUrlAndUserId(
            $url,
            $this->getUser()->getId(),
        );

        if (false === $entry) {
            $entry = new Entry($this->getUser());
            $entry->setUrl($url);
        }

        $data = $this->retrieveValueFromRequest($request);

        try {
            $contentProxy->updateEntry(
                $entry,
                $entry->getUrl(),
                [
                    'title' => !empty($data['title']) ? $data['title'] : $entry->getTitle(),
                    'html' => !empty($data['content']) ? $data['content'] : $entry->getContent(),
                    'url' => $entry->getUrl(),
                    'language' => !empty($data['language']) ? $data['language'] : $entry->getLanguage(),
                    'date' => !empty($data['publishedAt']) ? $data['publishedAt'] : $entry->getPublishedAt()?->format('Y-m-d H:i:s') ?? '',
                    // faking the open graph preview picture
                    'image' => !empty($data['picture']) ? $data['picture'] : $entry->getPreviewPicture(),
                    'authors' => isset($data['authors']) && \is_string($data['authors']) ? explode(',', $data['authors']) : $entry->getPublishedBy(),
                ],
            );
        } catch (\Exception $e) {
            $logger->error('Error while saving an entry', [
                'exception' => $e,
                'entry' => $entry,
            ]);
        }

        $this->applyEntryData($entry, $data, $contentProxy, $tagsAssigner, false);

        if (empty($entry->getDomainName())) {
            $contentProxy->setEntryDomainName($entry);
        }

        if (null === $entry->getTitle() || '' === $entry->getTitle()) {
            $contentProxy->setDefaultEntryTitle($entry);
        }

        $errors = $validator->validate($entry);

        if (\count($errors) > 0) {
            $errorsString = '';

            foreach ($errors as $error) {
                $errorsString .= $error->getMessage() . "\n";
            }

            throw new BadRequestHttpException($errorsString);
        }

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        // entry saved, dispatch event about it!
        $eventDispatcher->dispatch(new EntrySavedEvent($entry), EntrySavedEvent::NAME);

        return $this->sendResponse($entry);
    }

    /**
     * Change several properties of an entry.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Change several properties of an entry.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\RequestBody(
     *         description="Properties to update on the entry. Send them in the request body: the endpoint reads them from there, not from the query string.",
     *         required=false,
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(
     *                 property="title",
     *                 type="string",
     *             ),
     *             @OA\Property(
     *                 property="tags",
     *                 description="a comma-separated list of tags.",
     *                 type="string",
     *                 example="tag1,tag2,tag3",
     *             ),
     *             @OA\Property(
     *                 property="archive",
     *                 description="archived the entry.",
     *                 type="integer",
     *                 enum={"1", "0"},
     *                 default="0"
     *             ),
     *             @OA\Property(
     *                 property="starred",
     *                 description="starred the entry.",
     *                 type="integer",
     *                 enum={"1", "0"},
     *                 default="0"
     *             ),
     *             @OA\Property(
     *                 property="content",
     *                 description="Content of the entry",
     *                 type="string",
     *             ),
     *             @OA\Property(
     *                 property="language",
     *                 description="Language of the entry",
     *                 type="string",
     *             ),
     *             @OA\Property(
     *                 property="preview_picture",
     *                 description="Preview picture of the entry",
     *                 type="string",
     *             ),
     *             @OA\Property(
     *                 property="published_at",
     *                 description="Published date of the entry",
     *                 type="datetime|integer",
     *                 example="YYYY-MM-DDTHH:II:SS+TZ or a timestamp",
     *             ),
     *             @OA\Property(
     *                 property="authors",
     *                 description="Authors of the entry",
     *                 type="string",
     *                 example="Name Firstname,author2,author3",
     *             ),
     *             @OA\Property(
     *                 property="public",
     *                 description="will generate a public link for the entry",
     *                 type="integer",
     *                 enum={"1", "0"},
     *                 default="0"
     *             ),
     *             @OA\Property(
     *                 property="origin_url",
     *                 description="Origin url for the entry (from where you found it).",
     *                 type="string",
     *                 example="http://www.test.com/article.html",
     *             ),
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}.{_format}', name: 'api_patch_entries', methods: ['PATCH'], defaults: ['_format' => 'json'])]
    #[IsGranted('EDIT', subject: 'entry')]
    public function patchEntriesAction(Entry $entry, Request $request, ContentProxy $contentProxy, LoggerInterface $logger, TagsAssigner $tagsAssigner, EventDispatcherInterface $eventDispatcher)
    {
        $data = $this->retrieveValueFromRequest($request);

        // this is a special case where user want to manually update the entry content
        // the ContentProxy will only cleanup the html
        // and also we force to not re-fetch the content in case of error
        if (isset($data['content'])) {
            try {
                $contentProxy->updateEntry(
                    $entry,
                    $entry->getUrl(),
                    [
                        'html' => $data['content'],
                    ],
                    true,
                );
            } catch (\Exception $e) {
                $logger->error('Error while saving an entry', [
                    'exception' => $e,
                    'entry' => $entry,
                ]);
            }
        }

        $this->applyEntryData($entry, $data, $contentProxy, $tagsAssigner, true);

        if (empty($entry->getDomainName())) {
            $contentProxy->setEntryDomainName($entry);
        }

        if (null === $entry->getTitle() || '' === $entry->getTitle()) {
            $contentProxy->setDefaultEntryTitle($entry);
        }

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        // entry saved, dispatch event about it!
        $eventDispatcher->dispatch(new EntrySavedEvent($entry), EntrySavedEvent::NAME);

        return $this->sendResponse($entry);
    }

    /**
     * Reload an entry.
     * An empty response with HTTP Status 304 will be send if we weren't able to update the content (because it hasn't changed or we got an error).
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Reload an entry.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}/reload.{_format}', name: 'api_patch_entries_reload', methods: ['PATCH'], defaults: ['_format' => 'json'])]
    #[IsGranted('RELOAD', subject: 'entry')]
    public function patchEntriesReloadAction(Entry $entry, ContentProxy $contentProxy, LoggerInterface $logger, EventDispatcherInterface $eventDispatcher)
    {
        try {
            $contentProxy->updateEntry($entry, $entry->getUrl());
        } catch (\Exception $e) {
            $logger->error('Error while saving an entry', [
                'exception' => $e,
                'entry' => $entry,
            ]);

            return new JsonResponse([], 304);
        }

        // if refreshing entry failed, don't save it
        if ($this->fetchingErrorMessage === $entry->getContent()) {
            return new JsonResponse([], 304);
        }

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        // entry saved, dispatch event about it!
        $eventDispatcher->dispatch(new EntrySavedEvent($entry), EntrySavedEvent::NAME);

        return $this->sendResponse($entry);
    }

    /**
     * Delete **permanently** an entry.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Delete permanently an entry.",
     *     @OA\Parameter(
     *         name="expect",
     *         in="query",
     *         description="Only returns the id instead of the deleted entry's full entity if 'id' is specified.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"id", "entry"},
     *             default="entry"
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}.{_format}', name: 'api_delete_entries', methods: ['DELETE'], defaults: ['_format' => 'json'])]
    #[IsGranted('DELETE', subject: 'entry')]
    public function deleteEntriesAction(Entry $entry, Request $request, EventDispatcherInterface $eventDispatcher)
    {
        $expect = $request->query->get('expect', 'entry');

        if (!\in_array($expect, ['id', 'entry'], true)) {
            throw new BadRequestHttpException(\sprintf("expect: 'id' or 'entry' expected, %s given", $expect));
        }

        $response = $this->sendResponse([
            'id' => $entry->getId(),
        ]);

        // We clone $entry to keep id in returned object
        if ('entry' === $expect) {
            $e = clone $entry;
            $response = $this->sendResponse($e);
        }

        // entry deleted, dispatch event about it!
        $eventDispatcher->dispatch(new EntryDeletedEvent($entry), EntryDeletedEvent::NAME);

        $this->entityManager->remove($entry);
        $this->entityManager->flush();

        return $response;
    }

    /**
     * Retrieve all tags for an entry.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Retrieve all tags for an entry.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}/tags.{_format}', name: 'api_get_entries_tags', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[IsGranted('LIST_TAGS', subject: 'entry')]
    public function getEntriesTagsAction(Entry $entry)
    {
        return $this->sendResponse($entry->getTags());
    }

    /**
     * Add one or more tags to an entry.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Add one or more tags to an entry.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="tags",
     *         in="query",
     *         description="a comma-separated list of tags.",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             example="tag1,tag2,tag3",
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}/tags.{_format}', name: 'api_post_entries_tags', methods: ['POST'], defaults: ['_format' => 'json'])]
    #[IsGranted('TAG', subject: 'entry')]
    public function postEntriesTagsAction(Request $request, Entry $entry, TagsAssigner $tagsAssigner)
    {
        $tags = $request->request->get('tags', '');

        if (!empty($tags)) {
            $tagsAssigner->assignTagsToEntry($entry, $tags);
        }

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $this->sendResponse($entry);
    }

    /**
     * Permanently remove one tag for an entry.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Permanently remove one tag for an entry.",
     *     @OA\Parameter(
     *         name="entry",
     *         in="path",
     *         description="The entry ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="tag",
     *         in="path",
     *         description="The tag ID",
     *         required=true,
     *         @OA\Schema(
     *             type="integer",
     *             pattern="\w+",
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/{entry}/tags/{tag}.{_format}', name: 'api_delete_entries_tags', methods: ['DELETE'], defaults: ['_format' => 'json'])]
    #[IsGranted('UNTAG', subject: 'entry')]
    public function deleteEntriesTagsAction(Entry $entry, Tag $tag)
    {
        $entry->removeTag($tag);

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $this->sendResponse($entry);
    }

    /**
     * Handles an entries list delete tags from them.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Handles an entries list delete tags from them.",
     *     @OA\Parameter(
     *         name="list",
     *         in="query",
     *         description="Urls (as an array) to handle. A JSON array of urls [{'url': 'http://...','tags': 'tag1, tag2'}, {'url': 'http://...','tags': 'tag1, tag2'}]",
     *         required=true,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/tags/list.{_format}', name: 'api_delete_entries_tags_list', methods: ['DELETE'], defaults: ['_format' => 'json'])]
    #[IsGranted('DELETE_TAGS')]
    public function deleteEntriesTagsListAction(Request $request, TagRepository $tagRepository, EntryRepository $entryRepository)
    {
        $list = json_decode($request->query->get('list', '[]'));

        if (empty($list)) {
            return $this->sendResponse([]);
        }

        // handle multiple urls
        $results = [];

        foreach ($list as $key => $element) {
            $entry = $entryRepository->findByUrlAndUserId(
                $element->url,
                $this->getUser()->getId(),
            );

            $results[$key]['url'] = $element->url;
            $results[$key]['entry'] = $entry instanceof Entry ? $entry->getId() : false;

            $tags = $element->tags;

            if (false !== $entry && !(empty($tags)) && $this->authorizationChecker->isGranted('UNTAG', $entry)) {
                $tags = explode(',', $tags);

                foreach ($tags as $label) {
                    $label = trim($label);

                    $tag = $tagRepository->findOneByLabel($label);

                    if ($tag instanceof Tag) {
                        $entry->removeTag($tag);
                    }
                }

                $this->entityManager->persist($entry);
                $this->entityManager->flush();
            }
        }

        return $this->sendResponse($results);
    }

    /**
     * Handles an entries list and add tags to them.
     *
     * @Operation(
     *     tags={"Entries"},
     *     summary="Handles an entries list and add tags to them.",
     *     @OA\Parameter(
     *         name="list",
     *         in="query",
     *         description="Urls (as an array) to handle. A JSON array of urls [{'url': 'http://...','tags': 'tag1, tag2'}, {'url': 'http://...','tags': 'tag1, tag2'}]",
     *         required=true,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Returned when successful"
     *     )
     * )
     *
     * @return JsonResponse
     */
    #[Route(path: '/api/entries/tags/lists.{_format}', name: 'api_post_entries_tags_list', methods: ['POST'], defaults: ['_format' => 'json'])]
    #[IsGranted('CREATE_TAGS')]
    public function postEntriesTagsListAction(Request $request, EntryRepository $entryRepository, TagsAssigner $tagsAssigner)
    {
        $list = json_decode($request->query->get('list', '[]'));

        if (empty($list)) {
            return $this->sendResponse([]);
        }

        $results = [];

        // handle multiple urls
        foreach ($list as $key => $element) {
            $entry = $entryRepository->findByUrlAndUserId(
                $element->url,
                $this->getUser()->getId(),
            );

            $results[$key]['url'] = $element->url;
            $results[$key]['entry'] = $entry instanceof Entry ? $entry->getId() : false;

            $tags = $element->tags;

            if (false !== $entry && !(empty($tags)) && $this->authorizationChecker->isGranted('TAG', $entry)) {
                $tagsAssigner->assignTagsToEntry($entry, $tags);

                $this->entityManager->persist($entry);
                $this->entityManager->flush();
            }
        }

        return $this->sendResponse($results);
    }

    /**
     * Replace the hashedUrl keys in $results with the unhashed URL from the
     * request, as recorded in $urlHashMap.
     */
    private function replaceUrlHashes(array $results, array $urlHashMap)
    {
        $newResults = [];

        foreach ($results as $hash => $res) {
            if (isset($urlHashMap[$hash])) {
                $newResults[$urlHashMap[$hash]] = $res;
            } else {
                $newResults[$hash] = $res;
            }
        }

        return $newResults;
    }

    /**
     * Retrieve value from the request.
     * Used for POST & PATCH on an entry. Omitted keys are excluded; empty strings and null clear values.
     *
     * @return array
     */
    private function retrieveValueFromRequest(Request $request)
    {
        $parameters = [
            'title' => 'title',
            'tags' => 'tags',
            'archive' => 'isArchived',
            'starred' => 'isStarred',
            'public' => 'isPublic',
            'content' => 'content',
            'language' => 'language',
            'preview_picture' => 'picture',
            'published_at' => 'publishedAt',
            'authors' => 'authors',
            'origin_url' => 'origin_url',
        ];
        $data = [];

        foreach ($parameters as $parameter => $key) {
            if ($request->request->has($parameter)) {
                $value = \in_array($parameter, ['tags', 'authors'], true) ? $request->request->all()[$parameter] : $request->request->get($parameter);
                $data[$key] = '' === $value ? null : $value;
            }
        }

        return $data;
    }

    private function applyEntryData(Entry $entry, array $data, ContentProxy $contentProxy, TagsAssigner $tagsAssigner, bool $isPatch): void
    {
        if (\array_key_exists('content', $data) && null === $data['content']) {
            $entry->setContent(null);
            $entry->setReadingTime(0);
        }

        if (\array_key_exists('title', $data) && ($isPatch || null === $data['title'])) {
            $entry->setTitle($data['title']);
        }

        if (\array_key_exists('language', $data)) {
            if (null === $data['language']) {
                $entry->setLanguage(null);
            } else {
                $contentProxy->updateLanguage($entry, $data['language']);
            }
        }

        if (\array_key_exists('authors', $data)) {
            if (null === $data['authors'] || [] === $data['authors']) {
                $entry->setPublishedBy([]);
            } elseif (\is_string($data['authors'])) {
                $entry->setPublishedBy(explode(',', $data['authors']));
            }
        }

        if (\array_key_exists('picture', $data)) {
            if (null === $data['picture']) {
                $entry->setPreviewPicture(null);
            } else {
                $contentProxy->updatePreviewPicture($entry, $data['picture']);
            }
        }

        if (\array_key_exists('publishedAt', $data)) {
            if (null === $data['publishedAt']) {
                $entry->setPublishedAt(null);
            } else {
                $contentProxy->updatePublishedAt($entry, $data['publishedAt']);
            }
        }

        if (\array_key_exists('isArchived', $data)) {
            $entry->updateArchived((bool) $data['isArchived']);
        }

        if (\array_key_exists('isStarred', $data)) {
            $entry->updateStar((bool) $data['isStarred']);
        }

        if (\array_key_exists('tags', $data)) {
            if ($isPatch || null === $data['tags'] || [] === $data['tags']) {
                $entry->removeAllTags();
            }

            if (null !== $data['tags'] && [] !== $data['tags']) {
                $tagsAssigner->assignTagsToEntry($entry, $data['tags']);
            }
        }

        if (\array_key_exists('isPublic', $data)) {
            if ((bool) $data['isPublic'] && null === $entry->getUid()) {
                $entry->generateUid();
            } elseif (!(bool) $data['isPublic']) {
                $entry->cleanUid();
            }
        }

        if (\array_key_exists('origin_url', $data)) {
            $entry->setOriginUrl($data['origin_url']);
        }
    }
}
