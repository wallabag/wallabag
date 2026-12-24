<?php

namespace Wallabag\Menu;

use Knp\Menu\Attribute\AsMenuBuilder;
use Knp\Menu\FactoryInterface;
use Knp\Menu\ItemInterface;
use Knp\Menu\Provider\MenuProviderInterface;
use Wallabag\Entity\Entry;
use Wallabag\Helper\EntriesList;

readonly class MobileTopBarMenuBuilder
{
    public function __construct(
        private FactoryInterface $factory,
        private MenuProviderInterface $menus,
        private EntriesList $entriesList,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    #[AsMenuBuilder(name: 'wallabag_mobile_topbar')]
    public function createMenu(array $options): ItemInterface
    {
        $entry = $options['entry'] ?? null;

        if (!$entry instanceof Entry || !isset($options['redirect']) || !\is_string($options['redirect'])) {
            throw new \InvalidArgumentException('The entry and redirect options are required.');
        }

        $menu = $this->factory->createItem('mobile_topbar');
        $menu->setAttributes([
            'class' => 'hide-on-large-only',
            'data-controller' => 'sticky-nav',
            'data-action' => 'materialize--fab:click@window->sticky-nav#toggle',
        ]);

        $left = $menu->addChild('left');
        $left->addChild('sidebar', [
            'label' => 'menu',
            'linkAttributes' => [
                'data-target' => 'slide-out',
                'class' => 'sidenav-trigger',
            ],
            'extras' => [
                'kind' => 'button',
                'icon' => 'menu',
            ],
        ]);
        $lastList = $this->entriesList->getLast();
        $left->addChild('back', [
            'label' => 'menu.left.back_to_homepage',
            'linkAttributes' => [
                'class' => 'waves-effect',
            ],
            'extras' => [
                'icon' => 'arrow_back',
            ],
        ] + (null === $lastList ? [
            'route' => 'homepage',
        ] : [
            'uri' => $lastList,
        ]));

        $right = $menu->addChild('right', [
            'childrenAttributes' => [
                'class' => 'right',
            ],
        ]);

        foreach ($this->menus->get('wallabag_entry_actions', [
            'entry' => $entry,
            'redirect' => $options['redirect'],
        ])->getChildren() as $child) {
            $right->addChild($child->copy());
        }

        $right->removeChild('delete');

        foreach (['previous' => 'navigate_before', 'next' => 'navigate_next'] as $direction => $icon) {
            if (!isset($options[$direction . '_entry_id'])) {
                continue;
            }

            $label = 'entry.view.left_menu.' . $direction . '_article';
            $right->addChild($direction, [
                'route' => 'view',
                'routeParameters' => [
                    'id' => $options[$direction . '_entry_id'],
                    EntriesList::QUERY_PARAMETER => $lastList,
                ],
                'label' => $label,
                'linkAttributes' => [
                    'title' => $label,
                ],
                'extras' => [
                    'icon' => $icon,
                ],
            ]);
        }

        return $menu;
    }
}
