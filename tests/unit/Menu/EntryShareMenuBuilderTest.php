<?php

namespace Wallabag\Tests\Unit\Menu;

use Craue\ConfigBundle\Util\Config;
use Knp\Menu\MenuFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Helper\EntriesList;
use Wallabag\Menu\EntryShareMenuBuilder;

final class EntryShareMenuBuilderTest extends TestCase
{
    /**
     * @dataProvider availability
     */
    public function testSettingsPermissionsAndPublicUid(array $enabled, array $grants, bool $public, array $expected): void
    {
        $entry = new Entry(new User());
        $entry->setUrl('https://example.com/article?a=1&b=2');
        $entry->setTitle('<b>Example</b>');

        if ($public) {
            $entry->setUid('public-id');
        }

        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn ($permission): bool => \in_array($permission, $grants, true));
        $settings = $this->createMock(Config::class);
        $settings->method('get')->willReturnCallback(static fn ($name): string => \in_array($name, $enabled, true) ? '1' : '0');
        $menu = (new EntryShareMenuBuilder(new MenuFactory(), $authorization, $settings, new EntriesList(new RequestStack())))->createMenu([
            'entry' => $entry,
        ]);

        $this->assertSame($expected, array_keys($menu->getChildren()));
    }

    /**
     * @dataProvider shaarliOriginUrls
     */
    public function testShaarliOriginUrl(bool $shareOrigin, ?string $origin, string $expectedQuery): void
    {
        $entry = new Entry(new User());
        $entry->setUrl('https://example.com/article');
        $entry->setOriginUrl($origin);
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $settings = $this->createMock(Config::class);
        $settings->method('get')->willReturnMap([
            ['share_shaarli', '1'],
            ['shaarli_url', 'https://shaarli.example.com'],
            ['shaarli_share_origin_url', $shareOrigin ? '1' : '0'],
        ]);
        $menu = (new EntryShareMenuBuilder(new MenuFactory(), $authorization, $settings, new EntriesList(new RequestStack())))->createMenu([
            'entry' => $entry,
        ]);

        $this->assertSame(
            'https://shaarli.example.com/index.php?post=https%3A%2F%2Fexample.com%2Farticle&title=&tags=' . $expectedQuery,
            $menu->getChild('shaarli')->getUri(),
        );
    }

    public function testShareUrisKeepAngleBracketsAndDecodeEntities(): void
    {
        $entry = new Entry(new User());
        $entry->setUrl('https://example.com/article');
        $entry->setTitle('Why not std::atomic<com_ptr>? &amp; more');

        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $settings = $this->createMock(Config::class);
        $settings->method('get')->willReturnMap([
            ['share_twitter', '1'],
            ['share_shaarli', '1'],
            ['shaarli_url', 'https://shaarli.example.com'],
            ['shaarli_share_origin_url', '0'],
            ['share_diaspora', '1'],
            ['diaspora_url', 'https://diaspora.example.com'],
            ['share_unmark', '1'],
            ['unmark_url', 'https://unmark.example.com'],
            ['share_mail', '1'],
        ]);
        $menu = (new EntryShareMenuBuilder(new MenuFactory(), $authorization, $settings, new EntriesList(new RequestStack())))->createMenu([
            'entry' => $entry,
        ]);

        $title = 'Why not std::atomic<com_ptr>? & more';
        $encodedTitle = rawurlencode($title);

        $this->assertStringContainsString(
            'text=' . rawurlencode($title . ' https://example.com/article via @wallabagapp'),
            $menu->getChild('twitter')->getUri(),
        );
        $this->assertStringContainsString('&title=' . $encodedTitle . '&tags=', $menu->getChild('shaarli')->getUri());
        $this->assertStringContainsString('&title=' . $encodedTitle . '&notes=', $menu->getChild('diaspora')->getUri());
        $this->assertStringContainsString('&title=' . $encodedTitle . '&v=6', $menu->getChild('unmark')->getUri());
        $this->assertSame(
            'mailto:?subject=' . $encodedTitle . '&body=' . rawurlencode('https://example.com/article') . '%20via%20@wallabagapp',
            $menu->getChild('mail')->getUri(),
        );
    }

    public static function shaarliOriginUrls(): iterable
    {
        yield 'disabled' => [false, 'https://example.com/?q=é', ''];
        yield 'enabled with origin' => [true, 'https://example.com/?q=é', '&original_url=https%3A%2F%2Fexample.com%2F%3Fq%3D%C3%A9'];
        yield 'enabled without origin' => [true, null, '&original_url='];
    }

    public static function availability(): iterable
    {
        yield 'disabled' => [[], ['SHARE', 'UNSHARE'], true, []];
        yield 'public denied' => [['share_public'], [], true, []];
        yield 'share' => [['share_public'], ['SHARE'], false, ['public_link']];
        yield 'unshare needs uid' => [['share_public'], ['UNSHARE'], false, []];
        yield 'unshare' => [['share_public'], ['UNSHARE'], true, ['delete_public_link']];

        foreach (['twitter', 'shaarli', 'diaspora', 'unmark', 'linkding', 'mail'] as $provider) {
            yield $provider => [['share_' . $provider], [], false, [$provider]];
        }
    }

    public function testMissingEntryOption(): void
    {
        $builder = new EntryShareMenuBuilder(
            new MenuFactory(),
            $this->createMock(AuthorizationCheckerInterface::class),
            $this->createMock(Config::class),
            new EntriesList(new RequestStack()),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The entry option must be an Entry.');

        $builder->createMenu([]);
    }
}
