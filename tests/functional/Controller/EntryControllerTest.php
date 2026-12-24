<?php

namespace Wallabag\Tests\Functional\Controller;

use Craue\ConfigBundle\Util\Config;
use Doctrine\ORM\EntityManagerInterface;
use Graby\Graby;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Wallabag\Entity\Annotation;
use Wallabag\Entity\Config as ConfigEntity;
use Wallabag\Entity\Entry;
use Wallabag\Entity\SiteCredential;
use Wallabag\Entity\Tag;
use Wallabag\Entity\User;
use Wallabag\Enum\HomepageTarget;
use Wallabag\Helper\ContentProxy;
use Wallabag\Helper\CryptoProxy;
use Wallabag\Tests\Functional\WallabagTestCase;

class EntryControllerTest extends WallabagTestCase
{
    public const AN_URL_CONTAINING_AN_ARTICLE_WITH_IMAGE = 'https://www.20minutes.fr/sport/jo_2024/4095122-20240712-jo-paris-2024-saut-ange-bombe-comment-anne-hidalgo-va-plonger-seine-si-fait-vraiment';

    public $downloadImagesEnabled = false;

    public $url = 'https://www.20minutes.fr/sport/jo_2024/4095122-20240712-jo-paris-2024-saut-ange-bombe-comment-anne-hidalgo-va-plonger-seine-si-fait-vraiment';

    public $wrongUrl = 'wallabagIsAwesome';

    private string $entryDataTestAttribute = '[data-test="entry"]';

    /**
     * @after
     *
     * Ensure download_images_enabled is disabled after each script
     */
    public function tearDownImagesEnabled(): void
    {
        if ($this->downloadImagesEnabled) {
            $client = static::createClient();
            $client->getContainer()->get(Config::class)->set('download_images_enabled', '0');

            $this->downloadImagesEnabled = false;
        }
    }

    public function testLogin(): void
    {
        $client = $this->getTestClient();

        $client->request('GET', '/new');

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('login', $client->getResponse()->headers->get('location'));
    }

    /**
     * @group NetworkCalls
     */
    public function testQuickstart(): void
    {
        $this->logInAs('empty');
        $client = $this->getTestClient();

        $client->request('GET', '/unread/list');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $crawler = $client->followRedirect();

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertGreaterThan(1, $body = $crawler->filter('body')->extract(['_text']));
        $this->assertStringContainsString('quickstart.intro.title', $body[0]);

        // Test if quickstart is disabled when user has 1 entry
        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $this->url,
        ];

        $client->submit($form, $data);
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $client->followRedirect();

        $crawler = $client->request('GET', '/unread/list');
        $this->assertGreaterThan(1, $body = $crawler->filter('body')->extract(['_text']));
        $this->assertStringContainsString('entry.list.number_on_the_page', $body[0]);
    }

    public function testGetNew(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, $crawler->filter('input[type=url]'));
        $this->assertCount(1, $crawler->filter('form[name=entry]'));
    }

    /**
     * @group NetworkCalls
     */
    public function testPostNewViaBookmarklet(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/');
        $crawler = $client->followRedirect();

        $this->assertCount(5, $crawler->filter($this->entryDataTestAttribute));

        // Good URL
        $client->request('GET', '/bookmarklet', [
            'url' => $this->url,
        ]);
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $client->followRedirect();
        $client->request('GET', '/');
        $crawler = $client->followRedirect();
        $this->assertCount(6, $crawler->filter($this->entryDataTestAttribute));

        $em = $client->getContainer()
            ->get(EntityManagerInterface::class);
        $entry = $em
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($this->url, $this->getLoggedInUserId());
        $em->remove($entry);
        $em->flush();
    }

    public function testPostNewEmpty(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $client->submit($form);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
    }

    /**
     * @group NetworkCalls
     */
    public function testPostNewOk(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->getContainer()->get(Config::class)->set('store_article_headers', '1');

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $this->url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($this->url, $this->getLoggedInUserId());

        $this->assertInstanceOf(Entry::class, $content);
        $this->assertSame($this->url, $content->getUrl());
        $this->assertStringContainsString('Comment Hidalgo', $content->getTitle());
        $this->assertSame('fr', $content->getLanguage());
        $this->assertArrayHasKey('cache-control', $content->getHeaders());
        $client->getContainer()->get(Config::class)->set('store_article_headers', '0');
    }

    /**
     * @group NetworkCalls
     */
    public function testPostNewOkWithTaggingRules(): void
    {
        $this->logInAs('empty');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $this->url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($this->url, $this->getLoggedInUserId());

        $tags = $content->getTagsLabel();

        /*
         * Without the custom reading speed of `empty` user, it'll be inversed
         */
        $this->assertContains('longread', $tags);
        $this->assertNotContains('shortread', $tags);
    }

    /**
     * @group NetworkCalls
     */
    public function testPostWithMultipleAuthors(): void
    {
        $url = 'https://www.nature.com/articles/s41586-020-2649-2';
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($url, $this->getLoggedInUserId());

        $this->assertInstanceOf(Entry::class, $content);
        $this->assertSame('2020-09-16', $content->getPublishedAt()->format('Y-m-d'));
        $this->assertSame('en', $content->getLanguage());
        $authors = $content->getPublishedBy();
        $this->assertStringContainsString('Harris', $authors[0]);
        $this->assertStringContainsString('Millman', $authors[1]);
        $this->assertStringContainsString('van der Walt', $authors[2]);
        $this->assertStringContainsString('Gommers', $authors[3]);
    }

    public function testPostNewOkUrlExist(): void
    {
        $this->logInAs('admin');

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $this->url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl());
    }

    /**
     * @group NetworkCalls
     */
    public function testPostNewOkUrlExistWithAccent(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $url = 'https://www.aritylabs.com/post/106091708292/des-contr%C3%B4leurs-optionnels-gr%C3%A2ce-%C3%A0-constmissing';

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl());
    }

    /**
     * @group NetworkCalls
     */
    public function testPostNewOkUrlExistWithRedirection(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $url = 'https://wllbg.org/test-redirect/c51c';

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl());
    }

    public function testPostNewThatWillBeTagged(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $client->disableReboot(); // Keep the mocked fetcher across both submissions.

        $graby = $this->createMock(Graby::class);
        $graby->expects($this->exactly(2))
            ->method('fetchContent')
            ->willReturn([
                'title' => 'wallabag',
                'html' => '<p>A read-it-later application.</p>',
                'language' => 'en',
            ]);
        $client->getContainer()->set(Graby::class, $graby);

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url = 'https://github.com/wallabag/wallabag',
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/', $client->getResponse()->getTargetUrl());

        $em = $client->getContainer()
            ->get(EntityManagerInterface::class);
        $entry = $em
            ->getRepository(Entry::class)
            ->findOneByUrl($url);
        $tags = $entry->getTagsLabel();

        $this->assertCount(2, $tags);
        $this->assertContains('wallabag', $tags);
        $this->assertContains('foot', $tags);
        $this->assertSame('en', $entry->getLanguage());

        $em->remove($entry);
        $em->flush();

        // and now re-submit it to test the cascade persistence for tags after entry removal
        // related https://github.com/wallabag/wallabag/issues/2121
        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url = 'https://github.com/wallabag/wallabag/tree/master',
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/', $client->getResponse()->getTargetUrl());

        $entry = $em
            ->getRepository(Entry::class)
            ->findOneByUrl($url);

        $tags = $entry->getTagsLabel();

        $this->assertCount(2, $tags);
        $this->assertContains('wallabag', $tags);
        $this->assertContains('foot', $tags);

        $em->remove($entry);
        $em->flush();
    }

    /**
     * @group NetworkCalls
     */
    public function testBadFormatURL(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->getContainer()->get(Config::class)->set('store_article_headers', '1');

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $this->wrongUrl,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($this->wrongUrl, $this->getLoggedInUserId());

        $this->assertFalse($content);
    }

    public function testArchive(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/archive/list');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testUntagged(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/untagged/list');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testStarred(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/starred/list');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testWithAnnotations(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/annotated/list');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertCount(2, $crawler->filter('ol.entries > li'));
    }

    public function testRangeException(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/all/list/900');

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertSame('/all/list', $client->getResponse()->getTargetUrl());
    }

    public function testView(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://example.com/foo?bar=baz&qux=quux');
        $entry->setTitle('title foo');
        $entry->setContent('foo bar baz');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertGreaterThan(1, $body = $crawler->filter('body')->extract(['_text']));
        $this->assertStringContainsString($entry->getTitle(), $body[0]);

        $reportingLink = $crawler->filter('a[href^="mailto:siteconfig@wallabag.org"]');
        $this->assertCount(1, $reportingLink);
        $this->assertSame(
            'mailto:siteconfig@wallabag.org?subject=Wrong%20display%20in%20wallabag&body=http%3A%2F%2Fexample.com%2Ffoo%3Fbar%3Dbaz%26qux%3Dquux',
            $reportingLink->attr('href'),
        );
        $this->assertStringContainsString(
            'href="mailto:siteconfig@wallabag.org?subject=Wrong%20display%20in%20wallabag&amp;body=http%3A%2F%2Fexample.com%2Ffoo%3Fbar%3Dbaz%26qux%3Dquux"',
            $client->getResponse()->getContent(),
        );
    }

    public function testViewStripsHtmlFromAuthors(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://example.com/authors');
        $entry->setTitle('title with authors');
        $entry->setContent('foo bar baz');
        $entry->setPublishedBy([
            '<a href="https://evil.example">Alice</a>',
            '<em>Bob</em>',
        ]);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $authorLine = preg_replace('/\s+/', ' ', $crawler->filterXPath('//aside[contains(@class, "entry-info")]//li[i[normalize-space()="person"]]')->text());
        $this->assertStringContainsString('Alice, Bob', (string) $authorLine);
        $this->assertStringNotContainsString('<a href="https://evil.example">Alice</a>', $client->getResponse()->getContent());
        $this->assertStringNotContainsString('<em>Bob</em>', $client->getResponse()->getContent());
    }

    /**
     * @group NetworkCalls
     */
    public function testReload(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setTitle('title foo');
        $entry->setContent('');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $client->submit($crawler->selectButton('entry.view.left_menu.re_fetch_content')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $entry = $this->getEntityManager()
            ->getRepository(Entry::class)
            ->find($entry->getId());

        $this->assertNotEmpty($entry->getContent());
    }

    public function testReloadWithFetchingFailed(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://0.0.0.0/failed.html');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $client->submit($crawler->selectButton('entry.view.left_menu.re_fetch_content')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertSame(['flashes.entry.notice.entry_reloaded_failed'], $client->getContainer()->get(SessionInterface::class)->getFlashBag()->get('notice'));

        // force EntityManager to clear previous entity
        // otherwise, retrieve the same entity will retrieve change from the previous request :0
        $this->getEntityManager()->clear();
        $newContent = $this->getEntityManager()
            ->getRepository(Entry::class)
            ->find($entry->getId());

        $this->assertNotSame($client->getContainer()->getParameter('wallabag.fetching_error_message'), $newContent->getContent());
    }

    public function testReloadShowsOnlyTheReloadedMessage(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://0.0.0.0/reloaded.html');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $contentProxy = $this->getMockBuilder(ContentProxy::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['updateEntry'])
            ->getMock();
        $contentProxy->method('updateEntry')
            ->willReturnCallback(static function (Entry $entry): void {
                $entry->setTitle('Reloaded title');
                $entry->setContent('<p>Reloaded content.</p>');
                $entry->setDomainName('0.0.0.0');
            });

        $crawler = $client->request('GET', '/view/' . $entry->getId());
        $form = $crawler->selectButton('entry.view.left_menu.re_fetch_content')->form();

        $cookie = $client->getCookieJar()->all();
        $client = $this->getNewClient();
        $client->getCookieJar()->set($cookie[0]);
        $client->getContainer()->set(ContentProxy::class, $contentProxy);
        $client->submit($form);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertSame(['flashes.entry.notice.entry_reloaded'], $client->getContainer()->get(SessionInterface::class)->getFlashBag()->get('notice'));
    }

    public function testEdit(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/edit/' . $entry->getId());

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, $crawler->filter('input[id=entry_title]'));
        $this->assertCount(1, $crawler->filter('button[id=entry_save]'));
    }

    public function testEditUpdate(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/edit/' . $entry->getId());

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('button[id=entry_save]')->form();

        $data = [
            'entry[title]' => 'My updated title hehe :)',
            'entry[origin_url]' => 'https://example.io',
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $crawler = $client->followRedirect();

        $this->assertGreaterThan(1, $title = $crawler->filter('div[id=article] h1')->extract(['_text']));
        $this->assertStringContainsString('My updated title hehe :)', $title[0]);
        $originUrl = $crawler->filter('[data-tests="entry-origin-url"]')->text();
        $this->assertStringContainsString('example.io', $originUrl);
    }

    public function testEditRemoveOriginUrl(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/edit/' . $entry->getId());

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('button[id=entry_save]')->form();

        $data = [
            'entry[title]' => 'My updated title hehe :)',
            'entry[origin_url]' => '',
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $crawler = $client->followRedirect();

        $title = $crawler->filter('div[id=article] h1')->extract(['_text']);
        $this->assertGreaterThan(1, $title);
        $this->assertStringContainsString('My updated title hehe :)', $title[0]);

        $originUrl = $crawler->filter('[data-tests="entry-origin-url"]')->extract(['_text']);
        $this->assertCount(0, $originUrl);
    }

    public function testToggleArchive(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.set_as_read')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry->getId());

        $this->assertTrue($res->isArchived());
    }

    public function testToggleStar(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.star')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findOneById($entry->getId());

        $this->assertTrue($res->isStarred());
    }

    public function testDelete(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('POST', '/delete/' . $entry->getId());

        $this->assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertGreaterThan(1, $body = $crawler->filter('body')->extract(['_text']));
        $this->assertStringContainsString('400: Bad Request', $body[0]);
    }

    /**
     * It will create a new entry.
     * Browse to it.
     * Then remove it.
     *
     * And it'll check that user won't be redirected to the view page of the content when it had been removed
     */
    public function testViewAndDelete(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $client->getContainer()
            ->get(EntityManagerInterface::class);

        // add a new content to be removed later
        $user = $em
            ->getRepository(User::class)
            ->findOneByUserName('admin');

        $content = new Entry($user);
        $content->setUrl('http://1.1.1.1/entry');
        $content->setReadingTime(12);
        $content->setDomainName('domain.io');
        $content->setMimetype('text/html');
        $content->setTitle('test title entry');
        $content->setContent('This is my content /o/');
        $content->updateArchived(true);
        $content->setLanguage('fr');

        $em->persist($content);
        $em->flush();

        $crawler = $client->request('GET', '/view/' . $content->getId());
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.delete')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $client->followRedirect();
        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testViewAndDeleteRedirectsToTheLastList(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneByUserName('admin');
        $user->getConfig()->setActionMarkAsRead(ConfigEntity::REDIRECT_TO_CURRENT_PAGE);

        $content = new Entry($user);
        $content->setUrl('http://1.1.1.1/entry-to-delete');
        $content->setTitle('entry to delete');
        $content->updateArchived(true);
        $em->persist($content);
        $em->flush();

        $client->request('GET', '/archive/list');
        $crawler = $client->request('GET', '/view/' . $content->getId());
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.delete')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringEndsWith('/archive/list', $client->getResponse()->headers->get('Location'));
    }

    public function testBackButtonReturnsToTheListTheEntryWasOpenedFrom(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneByUserName('admin');
        $user->getConfig()->setActionMarkAsRead(ConfigEntity::REDIRECT_TO_CURRENT_PAGE);

        $content = new Entry($user);
        $content->setUrl('http://1.1.1.1/entry-opened-from-archive');
        $content->setTitle('entry opened from archive');
        $content->updateArchived(true);
        $content->setStarred(true);
        $em->persist($content);
        $em->flush();

        $crawler = $client->request('GET', '/archive/list');
        $viewUrl = $crawler->filter('a[href^="/view/' . $content->getId() . '?"]')->first()->attr('href');
        $this->assertSame('/view/' . $content->getId() . '?list=/archive/list', $viewUrl);

        $client->request('GET', '/starred/list');

        $crawler = $client->request('GET', $viewUrl);
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame('/archive/list', $crawler->filter('.left-bar li.border-bottom a')->attr('href'));
        $this->assertCount(1, $crawler->filter('nav a[href="/archive/list"] i:contains("arrow_back")'));

        $client->submit($crawler->filter('form[name=tag]')->form(), [
            'tag[label]' => 'back-button',
        ]);
        $this->assertSame($viewUrl, $client->getResponse()->headers->get('Location'));

        $crawler = $client->request('GET', $viewUrl);
        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.delete')->form());
        $this->assertSame('/archive/list', $client->getResponse()->headers->get('Location'));
    }

    public function testBackButtonIgnoresAnExternalList(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/starred/list');
        $crawler = $client->request('GET', '/view/' . $this->getLoggedInUser()->getEntries()->first()->getId() . '?list=//example.org');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame('/starred/list', $crawler->filter('.left-bar li.border-bottom a')->attr('href'));
    }

    public function testBackButtonIgnoresANonScalarList(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entryId = $this->getLoggedInUser()->getEntries()->first()->getId();
        $crawler = $client->request('GET', '/view/' . $entryId . '?list[]=/archive/list');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame('/edit/' . $entryId, $crawler->filter('a.title-edit')->attr('href'));
        $this->assertSame('/new-tag/' . $entryId, $crawler->filter('form[name=tag]')->attr('action'));
    }

    public function testTagFormKeepsTheListWhenItIsRenderedAgain(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entryId = $this->getLoggedInUser()->getEntries()->first()->getId();
        $crawler = $client->request('POST', '/new-tag/' . $entryId . '?list=/archive/list');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame('/new-tag/' . $entryId . '?list=/archive/list', $crawler->filter('form[name=tag]')->attr('action'));
    }

    /**
     * @dataProvider adjacentEntriesLists
     */
    public function testPreviousAndNextButtonsFollowTheList(string $list, array $expectedTitles): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $ids = $this->createAdjacentEntries($client);
        $list = str_replace('{id}', (string) $ids['first'], $list);

        foreach ($expectedTitles as $position => $title) {
            $crawler = $client->request('GET', '/view/' . $ids[$title] . '?' . http_build_query(['list' => $list]));

            $this->assertSame(200, $client->getResponse()->getStatusCode());
            $this->assertSame(
                [$expectedTitles[$position - 1] ?? null, $expectedTitles[$position + 1] ?? null],
                [
                    $this->getAdjacentEntryTitle($crawler, 'previousEntry', $ids, $list),
                    $this->getAdjacentEntryTitle($crawler, 'nextEntry', $ids, $list),
                ],
                $title,
            );
        }
    }

    public static function adjacentEntriesLists(): iterable
    {
        yield 'unread' => ['/unread/list?entry_filter[domainName]=adjacent.test', ['fourth', 'second', 'first']];
        yield 'archive' => ['/archive/list?entry_filter[domainName]=adjacent.test', ['third', 'fifth']];
        yield 'starred' => ['/starred/list?entry_filter[domainName]=adjacent.test', ['first', 'fifth', 'fourth']];
        yield 'all, whatever the page' => ['/all/list/3?entry_filter[domainName]=adjacent.test', ['fifth', 'fourth', 'third', 'second', 'first']];
        yield 'filtered' => ['/all/list?entry_filter[domainName]=adjacent.test&entry_filter[isStarred]=1', ['fifth', 'fourth', 'first']];
        yield 'search' => ['/search?search_entry[term]=adjacent.test', ['fifth', 'fourth', 'third', 'second', 'first']];
        yield 'search in the unread entries' => ['/search?search_entry[term]=adjacent.test&currentRoute=unread', ['fourth', 'second', 'first']];
        yield 'tag' => ['/tag/list/t:adjacent-tag', ['fourth', 'first']];
        yield 'same domain, without the entry it was opened from' => ['/domain/{id}', ['fifth', 'fourth', 'third', 'second']];
        yield 'annotated' => ['/annotated/list?entry_filter[domainName]=adjacent.test', ['fourth', 'second']];
    }

    public function testNextButtonIsKeptOnceTheEntryLeftTheList(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $ids = $this->createAdjacentEntries($client);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Entry::class)->find($ids['second'])->updateArchived(true);
        $em->flush();

        $list = '/unread/list?entry_filter[domainName]=adjacent.test';
        $crawler = $client->request('GET', '/view/' . $ids['second'] . '?' . http_build_query(['list' => $list]));

        $this->assertSame('fourth', $this->getAdjacentEntryTitle($crawler, 'previousEntry', $ids, $list));
        $this->assertSame('first', $this->getAdjacentEntryTitle($crawler, 'nextEntry', $ids, $list));
    }

    public function testPreviousAndNextButtonsFollowTheLastListWithoutListParameter(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $ids = $this->createAdjacentEntries($client);

        $client->request('GET', '/tag/list/t:adjacent-tag');
        $crawler = $client->request('GET', '/view/' . $ids['fourth']);

        $this->assertNull($this->getAdjacentEntryTitle($crawler, 'previousEntry', $ids, '/tag/list/t:adjacent-tag'));
        $this->assertSame('first', $this->getAdjacentEntryTitle($crawler, 'nextEntry', $ids, '/tag/list/t:adjacent-tag'));
    }

    /**
     * @dataProvider listsWithoutEntries
     */
    public function testPreviousAndNextButtonsAreHiddenWithoutAnEntriesList(string $list): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/view/' . $this->getLoggedInUser()->getEntries()->first()->getId() . '?' . http_build_query(['list' => $list]));

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertCount(0, $crawler->filter('[data-shortcuts-target=previousEntry], [data-shortcuts-target=nextEntry]'));
    }

    public static function listsWithoutEntries(): iterable
    {
        yield 'not a list' => ['/config'];
        yield 'unknown page' => ['/not/a/page'];
        yield 'page not available with GET' => ['/mass'];
        yield 'invalid filters' => ['/all/list?entry_filter=invalid'];
        yield 'invalid search' => ['/search?search_entry=invalid'];
        yield 'unknown tag' => ['/tag/list/not-a-tag'];
    }

    public function testBackButtonFallsBackToTheTagsWhenTheListTagIsDeleted(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $tag = (new Tag())->setLabel('lonely back button tag');
        $entry = new Entry($em->getRepository(User::class)->findOneByUserName('admin'));
        $entry->setUrl('http://1.1.1.1/lonely-back-button-tag');
        $entry->addTag($tag);
        $em->persist($entry);
        $em->flush();

        $tagList = '/tag/list/' . $tag->getSlug();
        $client->request('GET', $tagList);
        $crawler = $client->request('GET', '/view/' . $entry->getId() . '?list=' . $tagList);

        $client->submit($crawler->filter('form[action^="/remove-tag/' . $entry->getId() . '/' . $tag->getId() . '"]')->form());
        $crawler = $client->followRedirect();

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame('/tag/list', $crawler->filter('.left-bar li.border-bottom a')->attr('href'));

        $crawler = $client->request('GET', '/view/' . $entry->getId());
        $this->assertSame('/tag/list', $crawler->filter('.left-bar li.border-bottom a')->attr('href'));
    }

    public function testViewDoesNotMountControllersFromEntryContent(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://example.com/stimulus');
        $entry->setTitle('title stimulus');
        $entry->setContent('<div data-controller="annotations" data-annotations-search-url-value="http://attacker.example/c"><p>foo bar baz</p></div>');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertCount(1, $crawler->filter('[data-controller~="annotations"]'));
        $this->assertStringNotContainsString('attacker.example', $client->getResponse()->getContent());
        $this->assertStringContainsString('foo bar baz', $client->getResponse()->getContent());
    }

    public function testViewOtherUserEntry(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findOneByUsernameAndNotArchived('bob');

        $client->request('GET', '/view/' . $content->getId());

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testFilterOnReadingTime(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setReadingTime(22);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[readingTime][right_number]' => 22,
            'entry_filter[readingTime][left_number]' => 22,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnReadingTimeWithNegativeValue(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[readingTime][right_number]' => -22,
            'entry_filter[readingTime][left_number]' => -22,
        ];

        $crawler = $client->submit($form, $data);

        // forcing negative value results in no entry displayed
        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnReadingTimeOnlyUpper(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/all/list');
        $this->assertCount(6, $crawler->filter($this->entryDataTestAttribute));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setReadingTime(23);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/all/list');
        $this->assertCount(7, $crawler->filter($this->entryDataTestAttribute));

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[readingTime][right_number]' => 22,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(6, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnReadingTimeOnlyLower(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[readingTime][left_number]' => 22,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setReadingTime(23);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->submit($form, $data);
        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnUnreadStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/all/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[isUnread]' => true,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(5, $crawler->filter($this->entryDataTestAttribute));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->updateArchived(false);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->submit($form, $data);

        $this->assertCount(6, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnCreationDate(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $this->getEntityManager();

        $today = new \DateTimeImmutable();
        $tomorrow = $today->add(new \DateInterval('P1D'));
        $yesterday = $today->sub(new \DateInterval('P1D'));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://0.0.0.0/testFilterOnCreationDate');
        $entry->setCreatedAt($yesterday);
        $em->persist($entry);
        $em->flush();

        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[createdAt][left_date]' => $today->format('Y-m-d'),
            'entry_filter[createdAt][right_date]' => $tomorrow->format('Y-m-d'),
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(5, $crawler->filter($this->entryDataTestAttribute));

        $data = [
            'entry_filter[createdAt][left_date]' => $today->format('Y-m-d'),
            'entry_filter[createdAt][right_date]' => $today->format('Y-m-d'),
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(5, $crawler->filter($this->entryDataTestAttribute));

        $data = [
            'entry_filter[createdAt][left_date]' => '1970-01-01',
            'entry_filter[createdAt][right_date]' => '1970-01-01',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnAnnotatedStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/all/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[isAnnotated]' => true,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(2, $crawler->filter('ol.entries > li'));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);

        $em = $this->getTestClient()->getContainer()->get(EntityManagerInterface::class);
        $user = $em
            ->getRepository(User::class)
            ->findOneByUserName('admin');

        $annotation = new Annotation($user);
        $annotation->setEntry($entry);
        $annotation->setText('This is my annotation /o/');
        $annotation->setQuote('content');

        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->submit($form, $data);

        $this->assertCount(3, $crawler->filter('ol.entries > li'));
    }

    public function testFilterOnNotCorrectlyParsedStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/all/list');

        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[isNotParsed]' => true,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setNotParsed(true);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->submit($form, $data);

        $this->assertCount(2, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testPaginationWithFilter(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $crawler = $client->request('GET', '/config');

        $form = $crawler->filter('button[id=config_save]')->form();

        $data = [
            'config[items_per_page]' => '1',
        ];

        $client->submit($form, $data);

        $parameters = '?entry_filter%5BreadingTime%5D%5Bleft_number%5D=&entry_filter%5BreadingTime%5D%5Bright_number%5D=';

        $client->request('GET', 'unread/list' . $parameters);

        $this->assertStringContainsString($parameters, $client->getResponse()->getContent());

        // reset pagination
        $crawler = $client->request('GET', '/config');
        $form = $crawler->filter('button[id=config_save]')->form();
        $data = [
            'config[items_per_page]' => '12',
        ];
        $client->submit($form, $data);
    }

    public function testFilterOnDomainName(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $data = [
            'entry_filter[domainName]' => 'domain',
        ];

        $crawler = $client->submit($form, $data);
        $this->assertCount(4, $crawler->filter($this->entryDataTestAttribute));

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $data = [
            'entry_filter[domainName]' => 'dOmain',
        ];

        $crawler = $client->submit($form, $data);
        $this->assertCount(4, $crawler->filter($this->entryDataTestAttribute));

        $form = $crawler->filter('button[id=submit-filter]')->form();
        $data = [
            'entry_filter[domainName]' => 'wallabag',
        ];

        $crawler = $client->submit($form, $data);
        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $form['entry_filter[isArchived]']->tick();
        $form['entry_filter[isStarred]']->untick();
        $form['entry_filter[isUnread]']->untick();

        $crawler = $client->submit($form);
        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $form = $crawler->filter('button[id=submit-filter]')->form();
        $form['entry_filter[isArchived]']->untick();
        $form['entry_filter[isStarred]']->tick();

        $crawler = $client->submit($form);
        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterPreselectedStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $this->assertTrue($form['entry_filter[isUnread]']->hasValue());
        $this->assertFalse($form['entry_filter[isArchived]']->hasValue());
        $this->assertFalse($form['entry_filter[isStarred]']->hasValue());

        $crawler = $client->request('GET', '/starred/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $this->assertFalse($form['entry_filter[isUnread]']->hasValue());
        $this->assertFalse($form['entry_filter[isArchived]']->hasValue());
        $this->assertTrue($form['entry_filter[isStarred]']->hasValue());

        $crawler = $client->request('GET', '/all/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $this->assertFalse($form['entry_filter[isUnread]']->hasValue());
        $this->assertFalse($form['entry_filter[isArchived]']->hasValue());
        $this->assertFalse($form['entry_filter[isStarred]']->hasValue());
    }

    public function testFilterOnIsPublic(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $form['entry_filter[isPublic]']->tick();

        $crawler = $client->submit($form);
        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testPreviewPictureFilter(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $form['entry_filter[previewPicture]']->tick();

        $crawler = $client->submit($form);
        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testFilterOnLanguage(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setLanguage('fr');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/unread/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $data = [
            'entry_filter[language]' => 'fr',
        ];

        $crawler = $client->submit($form, $data);
        $this->assertCount(3, $crawler->filter($this->entryDataTestAttribute));

        $form = $crawler->filter('button[id=submit-filter]')->form();
        $data = [
            'entry_filter[language]' => 'en',
        ];

        $crawler = $client->submit($form, $data);
        $this->assertCount(2, $crawler->filter($this->entryDataTestAttribute));
    }

    public static function dataForSharedEntryUrl(): array
    {
        return [
            'http' => ['http://example.com/article', true],
            'https' => ['https://example.com/article', true],
            'uppercase scheme' => ['HTTPS://example.com/article', true],
            'javascript' => ['javascript://example.com/%0Aalert(document.domain)', false],
            'javascript mixed case' => ['JaVaScRiPt:alert(document.domain)', false],
            'javascript with leading space' => [' javascript:alert(document.domain)', false],
            'data' => ['data:text/html,<script>alert(document.domain)</script>', false],
        ];
    }

    /**
     * @dataProvider dataForSharedEntryUrl
     */
    public function testSharedEntryOnlyLinksToHttpUrls(string $url, bool $isLinked): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->getContainer()->get(Config::class)->set('share_public', '1');

        $content = new Entry($this->getLoggedInUser());
        $content->setUrl($url);
        $content->generateUid();
        $this->getEntityManager()->persist($content);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/share/' . $content->getUid());

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $link = $crawler->filter('header a.tool');

        if ($isLinked) {
            $this->assertCount(1, $link);
            $this->assertSame($url, $link->attr('href'));
        } else {
            // the url is never used as a link target
            $this->assertCount(0, $crawler->filter('header a'));
        }
    }

    public function testShareEntryPublicly(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        // sharing is enabled
        $client->getContainer()->get(Config::class)->set('share_public', '1');

        $content = new Entry($this->getLoggedInUser());
        $content->setUrl($this->url);
        $this->getEntityManager()->persist($content);
        $this->getEntityManager()->flush();

        $client = $this->getTestClient();

        // no uid
        $client->request('GET', '/share/' . $content->getUid());
        $this->assertSame(404, $client->getResponse()->getStatusCode());

        // generating the uid
        $crawler = $client->request('GET', '/view/' . $content->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.view.left_menu.public_link')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $shareUrl = $client->getResponse()->getTargetUrl();

        // use a new client to have a fresh empty session (instead of a logged one from the previous client)
        $client->restart();

        $client->request('GET', $shareUrl);

        // @TODO: understand why public & max-age are override after the response is return in the controller
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        // $this->assertStringContainsString('max-age=25200', $client->getResponse()->headers->get('cache-control'));
        // $this->assertStringContainsString('public', $client->getResponse()->headers->get('cache-control'));
        $this->assertStringContainsString('s-maxage=25200', $client->getResponse()->headers->get('cache-control'));
        // $this->assertStringNotContainsString('no-cache', $client->getResponse()->headers->get('cache-control'));
        $this->assertStringContainsString('og:title', $client->getResponse()->getContent());
        $this->assertStringContainsString('og:type', $client->getResponse()->getContent());
        $this->assertStringContainsString('og:url', $client->getResponse()->getContent());
        $this->assertStringContainsString('og:image', $client->getResponse()->getContent());

        // sharing is now disabled
        $client->getContainer()->get(Config::class)->set('share_public', '0');
        $client->request('GET', '/share/' . $content->getUid());
        $this->assertSame(404, $client->getResponse()->getStatusCode());

        // removing the share
        $client->getContainer()->get(Config::class)->set('share_public', '1');
        $this->logInAs('admin');
        $crawler = $client->request('GET', '/view/' . $content->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.view.left_menu.delete_public_link')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        // share is now removed
        $client->request('GET', '/share/' . $content->getUid());
        $this->assertSame(404, $client->getResponse()->getStatusCode());

        $client->getContainer()->get(Config::class)->set('share_public', '0');
    }

    /**
     * @group NetworkCalls
     */
    public function testNewEntryWithDownloadImagesEnabled(): void
    {
        $this->downloadImagesEnabled = true;
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $url = self::AN_URL_CONTAINING_AN_ARTICLE_WITH_IMAGE;
        $client->getContainer()->get(Config::class)->set('download_images_enabled', '1');

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $em = $client->getContainer()
            ->get(EntityManagerInterface::class);
        $wallabagUrl = $_ENV['WALLABAG_BASE_URL'];

        $entry = $em
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($url, $this->getLoggedInUserId());

        $this->assertInstanceOf(Entry::class, $entry);
        $this->assertSame($url, $entry->getUrl());
        $this->assertStringContainsString('Comment Hidalgo', $entry->getTitle());
        // instead of checking for the filename (which might change) check that the image is now local
        $this->assertStringContainsString(rtrim((string) $wallabagUrl, '/') . '/assets/images/', $entry->getContent());

        $client->getContainer()->get(Config::class)->set('download_images_enabled', '0');
    }

    /**
     * @depends testNewEntryWithDownloadImagesEnabled
     */
    public function testRemoveEntryWithDownloadImagesEnabled(): void
    {
        $this->downloadImagesEnabled = true;
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $url = self::AN_URL_CONTAINING_AN_ARTICLE_WITH_IMAGE;
        $client->getContainer()->get(Config::class)->set('download_images_enabled', '1');

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($url, $this->getLoggedInUserId());

        $crawler = $client->request('GET', '/view/' . $content->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.delete')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $client->getContainer()->get(Config::class)->set('download_images_enabled', '0');
    }

    public function testRedirectToHomepage(): void
    {
        $this->logInAs('empty');
        $client = $this->getTestClient();

        // Redirect to homepage
        $config = $this->getLoggedInUser()->getConfig();
        $config->setActionMarkAsRead(ConfigEntity::REDIRECT_TO_HOMEPAGE);
        $this->getEntityManager()->persist($config);

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);

        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.set_as_read')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/unread/list', $client->getResponse()->headers->get('location'));
    }

    public function testRedirectToCurrentPage(): void
    {
        $this->logInAs('empty');
        $client = $this->getTestClient();

        // Redirect to current page
        $config = $this->getLoggedInUser()->getConfig();
        $config->setActionMarkAsRead(ConfigEntity::REDIRECT_TO_CURRENT_PAGE);
        $this->getEntityManager()->persist($config);

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $this->getEntityManager()->persist($entry);

        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $client->submit($crawler->filter('.left-bar')->selectButton('entry.action.set_as_read')->form());

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/' . $entry->getId(), $client->getResponse()->headers->get('location'));
    }

    public function testFilterOnHttpStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('https://www.lemonde.fr/incorrect-url/');
        $entry->setHttpStatus('404');
        $this->getEntityManager()->persist($entry);

        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/all/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[httpStatus]' => 404,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setHttpStatus('200');
        $this->getEntityManager()->persist($entry);

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://www.nextinpact.com/news/101235-wallabag-alternative-libre-a-pocket-creuse-petit-a-petit-son-nid.htm');
        $entry->setHttpStatus('200');
        $this->getEntityManager()->persist($entry);

        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/all/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[httpStatus]' => 200,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(2, $crawler->filter($this->entryDataTestAttribute));

        $crawler = $client->request('GET', '/all/list');
        $form = $crawler->filter('button[id=submit-filter]')->form();

        $data = [
            'entry_filter[httpStatus]' => 1024,
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(9, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testSearch(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setTitle('test');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        // Search on unread list
        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'title',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(5, $crawler->filter($this->entryDataTestAttribute));

        // Add a check with useless spaces before and after the search term
        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => '  title ',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(5, $crawler->filter($this->entryDataTestAttribute));

        // Search on starred list
        $crawler = $client->request('GET', '/starred/list');

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://localhost/foo/bar');
        $entry->setTitle('testeur');
        $entry->setStarred(true);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'testeur',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $crawler = $client->request('GET', '/archive/list');

        // Added new article to test on archive list
        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://0.0.0.0/foo/baz/qux');
        $entry->setTitle('Le manège');
        $entry->updateArchived(true);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'manège',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $client->submit($crawler->filter('.tools, .tools-list')->selectButton('delete')->form());

        // test on list of all articles
        $crawler = $client->request('GET', '/all/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'wxcvbnqsdf', // a string not available in the database
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));

        // test url search on list of all articles
        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('http://domain/qux');
        $entry->setTitle('Le manège');
        $entry->updateArchived(true);
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/all/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'domain', // the search will match an entry with 'domain' in its url
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        // same as previous test but for case-sensitivity
        $crawler = $client->request('GET', '/all/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'doMain', // the search will match an entry with 'domain' in its url
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'annotation',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertCount(2, $crawler->filter($this->entryDataTestAttribute));
    }

    public function testSearchInAnnotations(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $user = $this->getLoggedInUser();

        // An entry with several tags and several matching annotations must be listed only once
        $entry = new Entry($user);
        $entry->setUrl('http://0.0.0.0/search-in-annotations');
        $entry->setTitle('An entry without the term');

        foreach (['search-tag-1', 'search-tag-2'] as $label) {
            $tag = (new Tag())->setLabel($label);
            $this->getEntityManager()->persist($tag);
            $entry->addTag($tag);
        }
        $this->getEntityManager()->persist($entry);

        foreach (['First Qwertyuiop note', 'second qwertyuiop note', 'unrelated note'] as $text) {
            $annotation = new Annotation($user);
            $annotation->setEntry($entry);
            $annotation->setText($text);
            $annotation->setQuote('quote');
            $this->getEntityManager()->persist($annotation);
        }

        // An entry with only non-matching annotations must not be listed
        $otherEntry = new Entry($user);
        $otherEntry->setUrl('http://0.0.0.0/search-in-annotations-other');
        $otherEntry->setTitle('Another entry without the term');
        $this->getEntityManager()->persist($otherEntry);

        $annotation = new Annotation($user);
        $annotation->setEntry($otherEntry);
        $annotation->setText('nothing to see');
        $annotation->setQuote('quote');
        $this->getEntityManager()->persist($annotation);

        $this->getEntityManager()->flush();

        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('form[name=search]')->form();
        $crawler = $client->submit($form, [
            'search_entry[term]' => 'QWERTYuiop',
        ]);

        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));
        $this->assertStringContainsString('/view/' . $entry->getId(), $crawler->filter($this->entryDataTestAttribute)->html());
    }

    public function testActionInSearchResults(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $config = $this->getLoggedInUser()->getConfig();
        $config->setActionMarkAsRead(ConfigEntity::REDIRECT_TO_CURRENT_PAGE);
        $this->getEntityManager()->persist($config);

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl($this->url);
        $entry->setTitle('ActionInSearchResults');
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();

        // Search on unread list
        $crawler = $client->request('GET', '/unread/list');

        $form = $crawler->filter('form[name=search]')->form();
        $data = [
            'search_entry[term]' => 'ActionInSearchResults',
        ];

        $crawler = $client->submit($form, $data);
        $currentUrl = $client->getRequest()->getUri();
        $form = $crawler->filter('.tools, .tools-list')->selectButton('delete')->form();
        $client->submit($form);
        $client->followRedirect();
        $nextUrl = $client->getRequest()->getUri();
        $this->assertSame($currentUrl, $nextUrl);
    }

    public static function dataForLanguage(): array
    {
        return [
            'ru' => [
                'https://ru.wikipedia.org/wiki/%D0%A0%D1%83%D1%81%D1%81%D0%BA%D0%B8%D0%B9_%D1%8F%D0%B7%D1%8B%D0%BA',
                'ru',
            ],
            'fr' => [
                'https://fr.wikipedia.org/wiki/Wallabag',
                'fr',
            ],
            'de' => [
                'https://de.wikipedia.org/wiki/Deutsche_Sprache',
                'de',
            ],
            'it' => [
                'https://it.wikipedia.org/wiki/Lingua_italiana',
                'it',
            ],
            'zh' => [
                'https://zh.wikipedia.org/wiki/%E7%8F%BE%E4%BB%A3%E6%A8%99%E6%BA%96%E6%BC%A2%E8%AA%9E',
                'zh',
            ],
            'pt_BR' => [
                'https://www.monpetitbresil.com/pages/quem-somos',
                'pt_BR',
            ],
            'es' => [
                'https://es.wikipedia.org/wiki/Idioma_espa%C3%B1ol',
                'es',
            ],
        ];
    }

    /**
     * @dataProvider dataForLanguage
     * @group NetworkCalls
     */
    public function testLanguageValidation($url, $expectedLanguage): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($url, $this->getLoggedInUserId());

        $this->assertInstanceOf(Entry::class, $content);
        $this->assertSame($url, $content->getUrl());
        $this->assertSame($expectedLanguage, $content->getLanguage());
    }

    public function testRestrictedArticle(): void
    {
        $url = 'https://www.monde-diplomatique.fr/2017/05/BONNET/57476';
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $em = $client->getContainer()->get(EntityManagerInterface::class);

        // enable restricted access
        $client->getContainer()->get(Config::class)->set('restricted_access', '1');

        // create a new site_credential
        $user = $client->getContainer()->get(TokenStorageInterface::class)->getToken()->getUser();
        $credential = new SiteCredential($user);
        $credential->setHost('monde-diplomatique.fr');
        $credential->setUsername($client->getContainer()->get(CryptoProxy::class)->crypt('foo'));
        $credential->setPassword($client->getContainer()->get(CryptoProxy::class)->crypt('bar'));

        $em->persist($credential);
        $em->flush();

        $contentProxy = $this->getMockBuilder(ContentProxy::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['updateEntry'])
            ->getMock();
        $contentProxy->expects($this->once())
            ->method('updateEntry')
            ->with($this->callback(static function (Entry $entry) use ($url): bool {
                self::assertSame($url, $entry->getUrl());

                return true;
            }))
            ->willReturnCallback(static function (Entry $entry): void {
                $entry->setTitle('Quand Manille manœuvre');
                $entry->setContent('<p>Article content.</p>');
                $entry->setDomainName('monde-diplomatique.fr');
            });

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        $cookie = $client->getCookieJar()->all();
        $client = $this->getNewClient();
        $client->getCookieJar()->set($cookie[0]);
        $client->getContainer()->set(ContentProxy::class, $contentProxy);
        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $crawler = $client->followRedirect();

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('flashes.entry.notice.entry_saved', $crawler->filter('body')->extract(['_text'])[0]);

        $content = $em
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($url, $this->getLoggedInUserId());

        $this->assertInstanceOf(Entry::class, $content);
        $this->assertSame('Quand Manille manœuvre', $content->getTitle());

        $client->getContainer()->get(Config::class)->set('restricted_access', '0');
    }

    public function testPostEntryWhenFetchFails(): void
    {
        $url = 'http://example.com/papers/email_tracking.pdf';
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $contentProxy = $this->getMockBuilder(ContentProxy::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['updateEntry'])
            ->getMock();
        $contentProxy->method('updateEntry')
            ->willThrowException(new \Exception('Test Fetch content fails'));

        $crawler = $client->request('GET', '/new');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name=entry]')->form();

        $data = [
            'entry[url]' => $url,
        ];

        /**
         * We generate a new client to be able to use Mock ContentProxy
         * Also we reinject the cookie from the previous client to keep the
         * session.
         */
        $cookie = $client->getCookieJar()->all();
        $client = $this->getNewClient();
        $client->getCookieJar()->set($cookie[0]);
        $client->getContainer()->set(ContentProxy::class, $contentProxy);
        $client->submit($form, $data);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId($url, $this->getLoggedInUserId());

        $this->assertSame('email_tracking.pdf', $content->getTitle());
        $this->assertSame('example.com', $content->getDomainName());
    }

    public function testEntryDeleteTagForm(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $entry = $em->getRepository(Entry::class)->findByUrlAndUserId('http://0.0.0.0/entry1', $this->getLoggedInUserId());
        $tag = $entry->getTags()[0];

        $crawler = $client->request('GET', '/view/' . $entry->getId());

        $link = $crawler->filter('body div#article div.tools ul.tags li.chip form')->extract(['action'])[0];

        $this->assertStringStartsWith(\sprintf('/remove-tag/%s/%s', $entry->getId(), $tag->getId()), $link);
    }

    public function testRandom(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/unread/random');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl(), 'Unread random');

        $client->request('GET', '/starred/random');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl(), 'Starred random');

        $client->request('GET', '/archive/random');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl(), 'Archive random');

        $client->request('GET', '/untagged/random');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl(), 'Untagged random');

        $client->request('GET', '/annotated/random');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl(), 'With annotations random');

        $client->request('GET', '/all/random');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/view/', $client->getResponse()->getTargetUrl(), 'All random');
    }

    public function testRandomFromFilteredList(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/unread/list');
        $this->assertSame('/unread/random', $crawler->filter('a[href*="/random"]')->attr('href'));

        // the unread status is checked by default when filtering from the unread list
        $form = $crawler->filter('button[id=submit-filter]')->form();
        $crawler = $client->submit($form, [
            'entry_filter[language]' => 'de',
        ]);

        // entry6 is in German too, but it is archived
        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $randomLink = $crawler->filter('a[href*="/random"]')->link();
        $this->assertStringContainsString('entry_filter%5BisUnread%5D=1', $randomLink->getUri());
        $this->assertStringContainsString('entry_filter%5Blanguage%5D=de', $randomLink->getUri());

        $client->click($randomLink);

        $entry = $this->getEntityManager()
            ->getRepository(Entry::class)
            ->findByUrlAndUserId('http://0.0.0.0/entry7', $this->getLoggedInUserId());

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringEndsWith('/view/' . $entry->getId(), $client->getResponse()->getTargetUrl());
    }

    public function testRandomWithFiltersMatchingNoEntry(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        // the only starred entry is in French
        $client->request('GET', '/starred/random', [
            'entry_filter' => ['language' => 'de'],
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertSame('/starred/list?entry_filter%5Blanguage%5D=de', $client->getResponse()->getTargetUrl());

        $crawler = $client->followRedirect();

        $this->assertCount(0, $crawler->filter($this->entryDataTestAttribute));
        $this->assertStringContainsString('flashes.entry.notice.no_random_entry', $crawler->filter('body')->extract(['_text'])[0]);
    }

    public function testRandomFromAnnotatedListFilteredOnAnnotatedStatus(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        // the annotated list already joins the annotations, the annotated filter must not join them again
        $crawler = $client->request('GET', '/annotated/list', [
            'entry_filter' => ['isAnnotated' => 1, 'language' => 'fr'],
        ]);

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertCount(1, $crawler->filter($this->entryDataTestAttribute));

        $client->click($crawler->filter('a[href*="/random"]')->link());

        $entry = $this->getEntityManager()
            ->getRepository(Entry::class)
            ->findByUrlAndUserId('http://0.0.0.0/entry2', $this->getLoggedInUserId());

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringEndsWith('/view/' . $entry->getId(), $client->getResponse()->getTargetUrl());
    }

    public function testMass(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry1 = new Entry($this->getLoggedInUser());
        $entry1->setUrl($this->url);
        $this->getEntityManager()->persist($entry1);

        $entry2 = new Entry($this->getLoggedInUser());
        $entry2->setUrl($this->url);
        $this->getEntityManager()->persist($entry2);

        $entry3 = new Entry($this->getLoggedInUser());
        $entry3->setUrl($this->url);
        $this->getEntityManager()->persist($entry3);

        $this->getEntityManager()->flush();

        $client = $this->getTestClient();

        $entries = [];
        $entries[] = $entry1Id = $entry1->getId();
        $entries[] = $entry2Id = $entry2->getId();

        $crawler = $client->request('GET', '/all/list');
        $token = $crawler->filter('#form_mass_action input[name=token]')->attr('value');

        // Mass actions : archive
        $client->request('POST', '/mass', [
            'token' => $token,
            'toggle-archive' => '',
            'entry-checkbox' => $entries,
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry1->getId());

        $this->assertTrue($res->isArchived());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry2->getId());

        $this->assertTrue($res->isArchived());

        $crawler = $client->request('GET', '/all/list');
        $token = $crawler->filter('#form_mass_action input[name=token]')->attr('value');

        // Mass actions : star
        $client->request('POST', '/mass', [
            'token' => $token,
            'toggle-star' => '',
            'entry-checkbox' => $entries,
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry1->getId());

        $this->assertTrue($res->isStarred());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry2->getId());

        $this->assertTrue($res->isStarred());

        $crawler = $client->request('GET', '/all/list');
        $token = $crawler->filter('#form_mass_action input[name=token]')->attr('value');

        // Mass actions : tag
        $client->request('POST', '/mass', [
            'token' => $token,
            'tag' => '',
            'tags' => 'foo',
            'entry-checkbox' => $entries,
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry1->getId());

        $this->assertContains('foo', $res->getTagsLabel());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry2->getId());

        $this->assertContains('foo', $res->getTagsLabel());

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry3->getId());

        $this->assertNotContains('foo', $res->getTagsLabel());

        $crawler = $client->request('GET', '/all/list');
        $token = $crawler->filter('#form_mass_action input[name=token]')->attr('value');

        // Mass actions : delete
        $client->request('POST', '/mass', [
            'token' => $token,
            'delete' => '',
            'entry-checkbox' => $entries,
        ]);

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry1Id);

        $this->assertNull($res);

        $res = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->find($entry2Id);

        $this->assertNull($res);
    }

    public function testGetSameDomainEntries(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $entry = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId('http://0.0.0.0/entry1', $this->getLoggedInUserId());

        \assert($entry instanceof Entry);

        $crawler = $client->request('GET', '/domain/' . $entry->getId());
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertCount(4, $crawler->filter('ol.entries > li'));
    }

    /**
     * @dataProvider provideDefaultViews
     */
    public function testHomepageRendersDefaultView(HomepageTarget $defaultHomepage, string $expectedRedirectUri): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneBy([
            'username' => 'admin',
        ]);
        $user->getConfig()->setDefaultHomepage($defaultHomepage);
        $em->flush();

        $client->request('GET', '/');

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString($expectedRedirectUri, $client->getResponse()->headers->get('Location'));

        $user->getConfig()->setDefaultHomepage(HomepageTarget::Unread);
        $em->flush();
    }

    public static function provideDefaultViews(): iterable
    {
        yield 'unread view redirects to unread list' => [HomepageTarget::Unread, '/unread/list'];
        yield 'all view redirects to all list' => [HomepageTarget::All, '/all/list'];
        yield 'archive view redirects to archive list' => [HomepageTarget::Archive, '/archive/list'];
        yield 'starred view redirects to starred list' => [HomepageTarget::Starred, '/starred/list'];
        yield 'tags view redirects to tag list' => [HomepageTarget::Tags, '/tag/list'];
    }

    /**
     * Create five entries, with two of them saved at the same time.
     *
     * @return array<string, int> The id of the entries, by title
     */
    private function createAdjacentEntries(KernelBrowser $client): array
    {
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneByUserName('admin');
        $tag = (new Tag())->setLabel('adjacent tag');
        $entries = [];

        foreach ([
            'first' => ['2020-01-01 10:00:00', null, '2020-02-03 10:00:00'],
            'second' => ['2020-01-02 10:00:00', null, null],
            'third' => ['2020-01-02 10:00:00', '2020-02-02 10:00:00', null],
            'fourth' => ['2020-01-04 10:00:00', null, '2020-02-01 10:00:00'],
            'fifth' => ['2020-01-05 10:00:00', '2020-02-01 10:00:00', '2020-02-02 10:00:00'],
        ] as $title => [$createdAt, $archivedAt, $starredAt]) {
            $entry = new Entry($user);
            $entry->setUrl('http://adjacent.test/' . $title);
            $entry->setDomainName('adjacent.test');
            $entry->setTitle($title);
            $entry->setCreatedAt(new \DateTime($createdAt));
            $entry->setArchived(null !== $archivedAt);
            $entry->setArchivedAt(null === $archivedAt ? null : new \DateTime($archivedAt));
            $entry->setStarred(null !== $starredAt);
            $entry->setStarredAt(null === $starredAt ? null : new \DateTime($starredAt));
            $em->persist($entry);
            $entries[$title] = $entry;
        }

        $entries['first']->addTag($tag);
        $entries['fourth']->addTag($tag);

        // the second one is returned twice by the list of the annotated entries
        foreach (['second', 'second', 'fourth'] as $title) {
            $annotation = new Annotation($user);
            $annotation->setEntry($entries[$title]);
            $annotation->setText('annotation');
            $annotation->setQuote('quote');
            $annotation->setRanges([]);
            $em->persist($annotation);
        }

        $em->flush();

        return array_map(static fn (Entry $entry): int => $entry->getId(), $entries);
    }

    /**
     * @param array<string, int> $ids
     */
    private function getAdjacentEntryTitle(Crawler $crawler, string $target, array $ids, string $list): ?string
    {
        $button = $crawler->filter('.left-bar a[data-shortcuts-target=' . $target . ']');

        if (0 === $button->count()) {
            return null;
        }

        $url = parse_url((string) $button->attr('href'));
        parse_str($url['query'] ?? '', $query);
        $this->assertSame(['list' => $list], $query);

        // the same button is available in the top bar on small screens
        $this->assertCount(1, $crawler->filter('nav .right a')->reduce(static fn (Crawler $link): bool => $link->attr('href') === $button->attr('href')));

        return array_search((int) basename($url['path'] ?? ''), $ids, true) ?: null;
    }
}
