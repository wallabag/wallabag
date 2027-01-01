<?php

namespace Wallabag\Controller;

use Sensio\Bundle\FrameworkExtraBundle\Configuration\IsGranted;
use Spiriit\Bundle\FormFilterBundle\Filter\FilterBuilderUpdaterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Annotation\Route;
use Wallabag\Entity\Entry;
use Wallabag\Form\Type\EntryFilterType;
use Wallabag\Helper\EntriesExport;
use Wallabag\Repository\EntryRepository;
use Wallabag\Repository\TagRepository;

/**
 * The try/catch can be removed once all formats will be implemented.
 * Still need implementation: txt.
 */
class ExportController extends AbstractController
{
    /**
     * Gets one entry content.
     *
     * @return Response
     */
    #[Route(path: '/export/{entry}.{format}', name: 'export_entry', methods: ['GET'], requirements: ['format' => 'epub|pdf|json|xml|txt|csv|md', 'entry' => '\d+'])]
    #[IsGranted('EXPORT', subject: 'entry')]
    public function downloadEntryAction(Request $request, EntryRepository $entryRepository, EntriesExport $entriesExport, string $format, Entry $entry)
    {
        try {
            return $entriesExport
                ->setEntries($entry)
                ->updateTitle('entry')
                ->updateAuthor('entry')
                ->exportAs($format);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
    }

    /**
     * Export all entries for current user.
     * The filters of the entries list, given in the query string, are applied too.
     *
     * @return Response
     */
    #[Route(path: '/export/{category}.{format}', name: 'export_entries', methods: ['GET'], requirements: ['format' => 'epub|pdf|json|xml|txt|csv|md', 'category' => 'all|unread|starred|archive|tag_entries|untagged|search|annotated|same_domain|domain_entries'])]
    #[IsGranted('EXPORT_ENTRIES')]
    public function downloadEntriesAction(Request $request, EntryRepository $entryRepository, TagRepository $tagRepository, EntriesExport $entriesExport, FilterBuilderUpdaterInterface $filterBuilderUpdater, string $format, string $category, int $entry = 0)
    {
        $method = ucfirst($category);
        $methodBuilder = 'getBuilderFor' . $method . 'ByUser';
        $title = $method;

        if ('tag_entries' === $category) {
            // entries of a tag can't be filtered
            $tag = $tagRepository->findOneBySlug($request->query->get('tag'));

            $entries = $entryRepository->findAllByTagId(
                $this->getUser()->getId(),
                $tag->getId(),
            );

            $title = 'Tag ' . $tag->getLabel();
        } else {
            if ('same_domain' === $category) {
                $qb = $entryRepository->getBuilderForSameDomainByUser(
                    $this->getUser()->getId(),
                    $request->query->getInt('entry'),
                );

                $title = 'Same domain';
            } elseif ('domain_entries' === $category) {
                $domain = (string) $request->query->get('domain');

                $qb = $entryRepository->getBuilderForDomainByUser(
                    $this->getUser()->getId(),
                    $domain,
                );

                $title = 'Domain ' . $domain;
            } elseif ('search' === $category) {
                $searchTerm = $request->query->all('search_entry')['term'] ?? '';
                $currentRoute = $request->query->get('currentRoute') ?? '';

                $qb = $entryRepository->getBuilderForSearchByUser(
                    $this->getUser()->getId(),
                    $searchTerm,
                    $currentRoute,
                );

                $title = 'Search ' . $searchTerm;
            } elseif ('annotated' === $category) {
                $qb = $entryRepository->getBuilderForAnnotationsByUser(
                    $this->getUser()->getId(),
                );

                $title = 'With annotations';
            } else {
                $qb = $entryRepository->$methodBuilder($this->getUser()->getId());
            }

            // the filter form queries the languages of the user, only build it for filtered exports
            if ($request->query->has('entry_filter')) {
                // export the same entries as the filtered list
                $form = $this->createForm(EntryFilterType::class);
                $form->submit($request->query->all('entry_filter'));
                $filterBuilderUpdater->addFilterConditions($form, $qb);

                // like the filtered list, titled "Filtered entries"
                if ('all' === $category) {
                    $title = 'Filtered';
                }
            }

            $entries = $qb->getQuery()->getResult();
        }

        try {
            return $entriesExport
                ->setEntries($entries)
                ->updateTitle($title)
                ->updateAuthor($method)
                ->exportAs($format);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
    }
}
