<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Helper;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Wallabag\Controller\EntryController;
use Wallabag\Helper\EntriesList;

class EntriesListTest extends TestCase
{
    public static function dataForSanitize(): iterable
    {
        yield 'list' => ['/archive/list', '/archive/list'];
        yield 'list with filters' => ['/all/list?entry_filter%5BisUnread%5D=1&page=2', '/all/list?entry_filter%5BisUnread%5D=1&page=2'];
        yield 'absolute url' => ['https://example.org/archive/list', null];
        yield 'protocol relative url' => ['//example.org/archive/list', null];
        yield 'backslash' => ['/\example.org', null];
        yield 'relative path' => ['archive/list', null];
        yield 'with a new line' => ["/archive/list\nLocation: https://example.org", null];
        yield 'not a string' => [['/archive/list'], null];
        yield 'null' => [null, null];
    }

    /**
     * @dataProvider dataForSanitize
     */
    public function testSanitize(mixed $url, ?string $expected): void
    {
        $this->assertSame($expected, EntriesList::sanitize($url));
    }

    public function testTheListFromTheQueryWinsOverTheSession(): void
    {
        $request = new Request([
            'list' => '/archive/list',
        ]);
        $request->setSession($this->createSession('/starred/list'));

        $this->assertSame('/archive/list', $this->createEntriesList($request)->getLast());
    }

    public function testTheSessionIsUsedWithoutValidListInTheQuery(): void
    {
        $request = new Request([
            'list' => '//example.org',
        ]);
        $request->setSession($this->createSession('/starred/list'));

        $entriesList = $this->createEntriesList($request);

        $this->assertNull($entriesList->getFromQuery());
        $this->assertSame('/starred/list', $entriesList->getLast());
    }

    public function testNothingWithoutListNorSession(): void
    {
        $this->assertNull($this->createEntriesList(new Request())->getLast());
        $this->assertNull((new EntriesList(new RequestStack()))->getLast());
    }

    private function createEntriesList(Request $request): EntriesList
    {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new EntriesList($requestStack);
    }

    private function createSession(string $lastList): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(EntryController::LAST_ENTRIES_LIST_SESSION_KEY, $lastList);

        return $session;
    }
}
