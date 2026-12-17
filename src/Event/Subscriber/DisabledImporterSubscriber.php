<?php

namespace Wallabag\Event\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

class DisabledImporterSubscriber implements EventSubscriberInterface
{
    /**
     * @var string[]
     */
    private readonly array $disabledRoutes;

    /**
     * @param array<string|null> $disabledImporters
     */
    public function __construct(array $disabledImporters = [])
    {
        $this->disabledRoutes = array_map(static fn (?string $alias): string => 'import_' . trim((string) $alias), $disabledImporters);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onKernelController',
        ];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        if ('quickstart' === $route) {
            $importers = [];

            foreach (['pocket_csv', 'readability', 'instapaper'] as $alias) {
                $importers[$alias] = !\in_array('import_' . $alias, $this->disabledRoutes, true);
            }

            $request->attributes->set('quickstart_importers', $importers);

            return;
        }

        if (\in_array($route, $this->disabledRoutes, true)) {
            throw new NotFoundHttpException('This importer is disabled.');
        }
    }
}
