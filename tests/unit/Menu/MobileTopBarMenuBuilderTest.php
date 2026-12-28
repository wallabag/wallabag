<?php

namespace Wallabag\Tests\Unit\Menu;

use Knp\Menu\MenuFactory;
use Knp\Menu\Provider\MenuProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Helper\EntriesList;
use Wallabag\Menu\MobileTopBarMenuBuilder;

final class MobileTopBarMenuBuilderTest extends TestCase
{
    /**
     * @dataProvider actions
     */
    public function testCompositionPreservesAvailableActions(array $names): void
    {
        $factory = new MenuFactory();
        $source = $factory->createItem('actions');

        foreach ($names as $name) {
            $source->addChild($name);
        }

        $provider = $this->createMock(MenuProviderInterface::class);
        $provider->method('get')->with('wallabag_entry_actions', $this->arrayHasKey('entry'))->willReturn($source);
        $menu = (new MobileTopBarMenuBuilder($factory, $provider, new EntriesList(new RequestStack())))->createMenu([
            'entry' => new Entry(new User()),
            'redirect' => '/view/1',
        ]);
        $actions = $menu->getChild('right');

        $this->assertSame(array_values(array_diff($names, ['delete'])), array_keys($actions->getChildren()));
        $this->assertSame($names, array_keys($source->getChildren()));

        foreach ($actions->getChildren() as $name => $item) {
            $this->assertNotSame($source->getChild($name), $item);
        }
    }

    public static function actions(): iterable
    {
        yield 'none' => [[]];
        yield 'native actions' => [['archive', 'star', 'delete']];
        yield 'delete only' => [['delete']];
        yield 'decorated actions' => [['custom', 'delete', 'star']];
    }

    public function testAdjacentEntriesAreAddedAfterTheActions(): void
    {
        $factory = new MenuFactory();
        $source = $factory->createItem('actions');
        $source->addChild('archive');
        $source->addChild('delete');
        $provider = $this->createMock(MenuProviderInterface::class);
        $provider->method('get')->willReturn($source);

        $menu = (new MobileTopBarMenuBuilder($factory, $provider, new EntriesList(new RequestStack())))->createMenu([
            'entry' => new Entry(new User()),
            'redirect' => '/view/1',
            'previous_entry_id' => 3,
            'next_entry_id' => 2,
        ]);

        $this->assertSame(['archive', 'previous', 'next'], array_keys($menu->getChild('right')->getChildren()));
    }

    public function testMissingRedirectOption(): void
    {
        $builder = new MobileTopBarMenuBuilder(new MenuFactory(), $this->createMock(MenuProviderInterface::class), new EntriesList(new RequestStack()));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The entry and redirect options are required.');

        $builder->createMenu([
            'entry' => new Entry(new User()),
        ]);
    }
}
