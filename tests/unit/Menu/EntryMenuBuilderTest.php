<?php

namespace Wallabag\Tests\Unit\Menu;

use Craue\ConfigBundle\Util\Config;
use Knp\Menu\ItemInterface;
use Knp\Menu\MenuFactory;
use Knp\Menu\Provider\MenuProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Helper\EntriesList;
use Wallabag\Menu\EntryMenuBuilder;
use Wallabag\Twig\WallabagExtension;

final class EntryMenuBuilderTest extends TestCase
{
    /**
     * @dataProvider availability
     */
    public function testReaderSpecificActions(array $grants, bool $print, array $expected): void
    {
        $entry = new Entry(new User());
        $entry->setUrl('https://example.com/article');
        $factory = new MenuFactory();
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn ($permission): bool => \in_array($permission, $grants, true));
        $settings = $this->createMock(Config::class);
        $settings->method('get')->with('show_printlink')->willReturn($print ? '1' : '0');
        $provider = $this->createMock(MenuProviderInterface::class);
        $provider->method('get')->willReturnCallback(static fn (): ItemInterface => $factory->createItem('child'));
        $extension = $this->createMock(WallabagExtension::class);
        $extension->method('generateArticleReportingUrl')->willReturn('mailto:report@example.com');
        $menu = (new EntryMenuBuilder($factory, $authorization, $settings, $provider, $extension, new EntriesList(new RequestStack())))->createMenu([
            'entry' => $entry,
            'redirect' => '/view/1',
        ]);

        foreach (['reload', 'random', 'print'] as $name) {
            $this->assertSame(\in_array($name, $expected, true), null !== $menu->getChild($name), $name);
        }

        $this->assertNotNull($menu->getChild('add_tag'));
    }

    public static function availability(): iterable
    {
        yield 'none' => [[], false, []];
        yield 'reload' => [['RELOAD'], false, ['reload']];
        yield 'random' => [['LIST_ENTRIES'], false, ['random']];
        yield 'print setting' => [[], true, ['print']];
    }

    /**
     * @dataProvider adjacentEntries
     */
    public function testAdjacentEntries(array $options, array $expected): void
    {
        $factory = new MenuFactory();
        $provider = $this->createMock(MenuProviderInterface::class);
        $provider->method('get')->willReturnCallback(static fn (): ItemInterface => $factory->createItem('child'));
        $menu = (new EntryMenuBuilder(
            $factory,
            $this->createMock(AuthorizationCheckerInterface::class),
            $this->createMock(Config::class),
            $provider,
            $this->createMock(WallabagExtension::class),
            new EntriesList(new RequestStack()),
        ))->createMenu([
            'entry' => new Entry(new User()),
            'redirect' => '/view/1',
        ] + $options);

        $this->assertSame(['back', ...$expected, 'original'], \array_slice(array_keys($menu->getChildren()), 0, \count($expected) + 2));
    }

    public static function adjacentEntries(): iterable
    {
        yield 'no option' => [[], []];
        yield 'none' => [['previous_entry_id' => null, 'next_entry_id' => null], []];
        yield 'first of the list' => [['previous_entry_id' => null, 'next_entry_id' => 2], ['next']];
        yield 'last of the list' => [['previous_entry_id' => 3, 'next_entry_id' => null], ['previous']];
        yield 'both' => [['previous_entry_id' => 3, 'next_entry_id' => 2], ['previous', 'next']];
    }

    public function testMissingRedirectOption(): void
    {
        $builder = new EntryMenuBuilder(
            new MenuFactory(),
            $this->createMock(AuthorizationCheckerInterface::class),
            $this->createMock(Config::class),
            $this->createMock(MenuProviderInterface::class),
            $this->createMock(WallabagExtension::class),
            new EntriesList(new RequestStack()),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The entry and redirect options are required.');

        $builder->createMenu([
            'entry' => new Entry(new User()),
        ]);
    }
}
