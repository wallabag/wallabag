<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Menu;

use Knp\Menu\MenuFactory;
use PHPUnit\Framework\TestCase;
use Wallabag\Menu\AboutTabsMenuBuilder;

final class AboutTabsMenuBuilderTest extends TestCase
{
    public function testAvailableTabs(): void
    {
        $menu = (new AboutTabsMenuBuilder(new MenuFactory()))->createMenu([]);

        $this->assertSame(['#set1', '#set2', '#set3', '#set4'], array_values(array_map(static fn ($item): ?string => $item->getUri(), $menu->getChildren())));
    }
}
