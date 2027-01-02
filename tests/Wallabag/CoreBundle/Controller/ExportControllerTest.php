<?php

namespace Tests\Wallabag\CoreBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Tests\Wallabag\CoreBundle\WallabagCoreTestCase;
use Wallabag\AnnotationBundle\Entity\Annotation;
use Wallabag\CoreBundle\Entity\Entry;
use Wallabag\CoreBundle\Entity\Tag;
use Wallabag\CoreBundle\Helper\EntriesExport;
use Wallabag\UserBundle\Entity\User;

class ExportControllerTest extends WallabagCoreTestCase
{
    private $adminEntry;
    private $bobEntry;
    private $sameDomainEntry;
    private $sameDomainEntry2;

    public function testLogin()
    {
        $client = $this->getTestClient();

        $client->request('GET', '/export/unread.csv');

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('login', $client->getResponse()->headers->get('location'));
    }

    public function testUnknownCategoryExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/export/awesomeness.epub');

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testUnknownFormatExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/export/unread.xslx');

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testUnsupportedFormatExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/export/unread.doc');
        $this->assertSame(404, $client->getResponse()->getStatusCode());

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findOneByUsernameAndNotArchived('admin');

        $client->request('GET', '/export/' . $content->getId() . '.doc');
        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testNonExistingEntryId()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/export/0.mobi');

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testForbiddenEntryId()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $content = $client->getContainer()
            ->get('doctrine.orm.entity_manager')
            ->getRepository(Entry::class)
            ->findOneByUsernameAndNotArchived('bob');

        $client->request('GET', '/export/' . $content->getId() . '.mobi');

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testEpubExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        ob_start();
        $crawler = $client->request('GET', '/export/archive.epub');
        ob_end_clean();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/epub+zip', $headers->get('content-type'));
        $this->assertSame('attachment; filename="Archive articles.epub"', $headers->get('content-disposition'));
        $this->assertSame('binary', $headers->get('content-transfer-encoding'));
    }

    public function testEpubExportEscapesXmlSpecialCharacters()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneByUserName('admin');

        $entry = new Entry($user);
        $entry->setUrl('http://example.com/article?foo=bar&baz=qux');
        $entry->setTitle('D&D <test> article');
        $entry->setContent('<p>valid content</p>');
        $entry->setLanguage('en');
        $entry->setDomainName('example.com');
        $entry->setMimetype('text/html');
        $entry->setCreatedAt(new \DateTimeImmutable());
        $em->persist($entry);
        $em->flush();

        $response = $client->getContainer()
            ->get(EntriesExport::class)
            ->setEntries($entry)
            ->updateTitle('entry')
            ->updateAuthor('entry')
            ->exportAs('epub');

        $this->assertSame(200, $response->getStatusCode());

        $epubFilename = tempnam(sys_get_temp_dir(), 'wallabag-epub-');
        file_put_contents($epubFilename, $response->getContent());

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($epubFilename));

        $opf = $zip->getFromName('OEBPS/book.opf');
        $this->assertIsString($opf);
        $this->assertXmlStringEqualsXmlString($opf, $opf);
        $this->assertStringContainsString('D&amp;D &lt;test&gt; article', $opf);

        $cover = $zip->getFromName('OEBPS/' . sha1($entry->getUrl() . ':' . $entry->getTitle()) . '_cover.html');
        $this->assertIsString($cover);
        $this->assertXmlStringEqualsXmlString($cover, $cover);
        $this->assertStringContainsString('href="http://example.com/article?foo=bar&amp;baz=qux"', $cover);

        $epub3Toc = $zip->getFromName('OEBPS/epub3toc.xhtml');
        $this->assertIsString($epub3Toc);
        $this->assertXmlStringEqualsXmlString($epub3Toc, $epub3Toc);

        $zip->close();
        unlink($epubFilename);

        $em->remove($entry);
        $em->flush();
    }

    public function testEpubExportDoesNotEmbedReferencedFiles()
    {
        $secretFilename = tempnam(sys_get_temp_dir(), 'wallabag-secret-');
        file_put_contents($secretFilename, 'WALLABAG-SECRET-MARKER');
        $imageFilename = tempnam(sys_get_temp_dir(), 'wallabag-image-');
        file_put_contents($imageFilename, $this->getOnePixelPng());

        $baseUrl = $this->getTestClient()->getContainer()->getParameter('domain_name');
        $files = $this->exportToEpub(
            '<link href="' . $secretFilename . '"/><img src="' . $imageFilename . '"/><img src="' . $baseUrl . '/assets/images/../../img/appicon/apple-touch-icon-152.png"/>',
            $imageFilename
        );

        unlink($secretFilename);
        unlink($imageFilename);

        foreach ($files as $name => $data) {
            $this->assertStringNotContainsString('OEBPS/images/', $name);
            $this->assertStringNotContainsString('WALLABAG-SECRET-MARKER', $data);
        }
    }

    public function testEpubExportEmbedsImagesStoredByWallabag()
    {
        $folder = $this->getTestClient()->getContainer()->getParameter('kernel.project_dir') . '/web/assets/images/test-export';
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        file_put_contents($folder . '/image.png', $this->getOnePixelPng());

        $imageUrl = $this->getTestClient()->getContainer()->getParameter('domain_name') . '/assets/images/test-export/image.png';
        $files = $this->exportToEpub('<img src="' . $imageUrl . '" srcset="' . $imageUrl . ' 2x"/>', $imageUrl);

        unlink($folder . '/image.png');
        rmdir($folder);

        $this->assertArrayHasKey('OEBPS/images/cover.png', $files);
        $this->assertCount(2, preg_grep('#^OEBPS/images/#', array_keys($files)));
    }

    public function testMobiExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $content = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findOneByUsernameAndNotArchived('admin');

        ob_start();
        $crawler = $client->request('GET', '/export/' . $content->getId() . '.mobi');
        ob_end_clean();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/x-mobipocket-ebook', $headers->get('content-type'));
        $this->assertSame('attachment; filename="' . $this->getSanitizedFilename($content->getTitle()) . '.mobi"', $headers->get('content-disposition'));
        $this->assertSame('binary', $headers->get('content-transfer-encoding'));
    }

    public function testPdfExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        ob_start();
        $crawler = $client->request('GET', '/export/all.pdf');
        ob_end_clean();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/pdf', $headers->get('content-type'));
        $this->assertSame('attachment; filename="All articles.pdf"', $headers->get('content-disposition'));
        $this->assertSame('binary', $headers->get('content-transfer-encoding'));

        ob_start();
        $crawler = $client->request('GET', '/export/tag_entries.pdf?tag=t:foo-bar');
        ob_end_clean();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/pdf', $headers->get('content-type'));
        $this->assertSame('attachment; filename="Tag foo bar articles.pdf"', $headers->get('content-disposition'));
        $this->assertSame('binary', $headers->get('content-transfer-encoding'));
    }

    public function testPdfExportWithNonWesternCharacters()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setTitle('Zażółć');
        $entry->setContent('<p>Привет</p><pre>Ελληνικά</pre>');
        $entry->setCreatedAt(new \DateTimeImmutable());

        $pdf = $client->getContainer()
            ->get(EntriesExport::class)
            ->setEntries($entry)
            ->updateTitle('entry')
            ->updateAuthor('entry')
            ->exportAs('pdf')
            ->getContent();

        // the text is written in UTF-16 with the embedded fonts, in compressed streams
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $streams);
        $text = implode('', array_map(static fn (string $stream): string => (string) @gzuncompress($stream), $streams[1]));

        foreach (['Zażółć', 'Привет', 'Ελληνικά'] as $word) {
            $this->assertTrue(str_contains($text, mb_convert_encoding($word, 'UTF-16BE', 'UTF-8')), sprintf('"%s" is missing in the PDF', $word));
        }
    }

    public function testTxtExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        ob_start();
        $crawler = $client->request('GET', '/export/all.txt');
        ob_end_clean();
        $output = $client->getInternalResponse()->getContent();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('text/plain; charset=UTF-8', $headers->get('content-type'));
        $this->assertSame('attachment; filename="All articles.txt"', $headers->get('content-disposition'));
        $this->assertSame('UTF-8', $headers->get('content-transfer-encoding'));

        $entry = $this->getEntityManager()->getRepository(Entry::class)->findOneByUser($this->getLoggedInUserId());
        $this->assertStringContainsString($entry->getTitle(), $output);
    }

    public function testIterateInBatchesKeepsOrderWithoutDuplicates()
    {
        $this->logInAs('admin');
        $this->getTestClient();

        $repository = $this->getEntityManager()->getRepository(Entry::class);
        $builder = $repository->getBuilderForAnnotationsByUser($this->getLoggedInUserId())->addOrderBy('e.id', 'DESC');
        $entries = (clone $builder)->getQuery()->getResult();

        $annotation = new Annotation($entries[0]->getUser());
        $annotation->setEntry($entries[0]);
        $annotation->setText('second annotation');
        $annotation->setQuote('quote');
        $this->getEntityManager()->persist($annotation);
        $this->getEntityManager()->flush();

        $ids = [];
        $annotations = [];
        foreach ($repository->iterateInBatches($builder, ['annotations'], 1) as $entry) {
            $ids[] = $entry->getId();
            $annotations[] = \count($entry->getAnnotations());
        }

        $this->assertSame(array_map(fn (Entry $entry) => $entry->getId(), $entries), $ids);
        $this->assertSame(2, $annotations[0]);
    }

    public function testIterateInBatchesOnlyDetachesTheTagsItLoaded()
    {
        $this->logInAs('admin');
        $this->getTestClient();

        $userId = $this->getLoggedInUserId();
        $entityManager = $this->getEntityManager();
        $entityManager->clear();

        $managedTag = $entityManager->getRepository(Tag::class)->findOneByLabel('foo');
        $repository = $entityManager->getRepository(Entry::class);

        $tags = [];
        foreach ($repository->iterateInBatches($repository->getBuilderForAllByUser($userId), ['tags'], 1) as $entry) {
            foreach ($entry->getTags() as $tag) {
                $tags[$tag->getLabel()][] = $tag;
            }
        }

        $this->assertTrue($entityManager->contains($managedTag));
        $this->assertContains($managedTag, $tags['foo']);

        unset($tags['foo']);
        $this->assertNotEmpty($tags);

        foreach ($tags as $loadedTags) {
            foreach ($loadedTags as $tag) {
                $this->assertFalse($entityManager->contains($tag));
            }
        }
    }

    public function testCsvExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        // to be sure results are the same
        $contentInDB = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->createQueryBuilder('e')
            ->select('e, t')
            ->leftJoin('e.user', 'u')
            ->leftJoin('e.tags', 't')
            ->where('u.username = :username')->setParameter('username', 'admin')
            ->andWhere('e.isArchived = true')
            ->getQuery()
            ->getArrayResult();

        ob_start();
        $crawler = $client->request('GET', '/export/archive.csv');
        ob_end_clean();
        $output = $client->getInternalResponse()->getContent();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/csv', $headers->get('content-type'));
        $this->assertSame('attachment; filename="Archive articles.csv"', $headers->get('content-disposition'));
        $this->assertSame('UTF-8', $headers->get('content-transfer-encoding'));

        $csv = str_getcsv($output, "\n");

        $this->assertGreaterThan(1, $csv);
        // +1 for title line
        $this->assertCount(\count($contentInDB) + 1, $csv);
        $this->assertSame('Title;URL;Content;Tags;"MIME Type";Language;"Creation date"', $csv[0]);
        $this->assertStringContainsString($contentInDB[0]['title'], $csv[1]);
        $this->assertStringContainsString($contentInDB[0]['url'], $csv[1]);
        $this->assertStringContainsString($contentInDB[0]['content'], $csv[1]);
        $this->assertStringContainsString($contentInDB[0]['mimetype'], $csv[1]);
        $this->assertStringContainsString($contentInDB[0]['language'], $csv[1]);
        $this->assertStringContainsString($contentInDB[0]['createdAt']->format('d/m/Y h:i:s'), $csv[1]);

        foreach ($contentInDB[0]['tags'] as $tag) {
            $this->assertStringContainsString($tag['label'], $csv[1]);
        }
    }

    public function testCsvExportKeepsWordsOnSeparateLinesApart()
    {
        $this->logInAs('empty');
        $client = $this->getTestClient();

        $entry = new Entry($this->getLoggedInUser());
        $entry->setUrl('https://example.org/lines');
        $entry->setTitle('Lines');
        $entry->setContent("<p>one\ntwo\r\nthree</p>");

        $em = $this->getEntityManager();
        $em->persist($entry);
        $em->flush();

        $client->request('GET', '/export/all.csv');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString(';"<p>one two three</p>";', $client->getInternalResponse()->getContent());
    }

    public function testJsonExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $contentInDB = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->findByUrlAndUserId('http://0.0.0.0/entry1', $this->getLoggedInUserId());

        ob_start();
        $crawler = $client->request('GET', '/export/' . $contentInDB->getId() . '.json');
        ob_end_clean();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/json', $headers->get('content-type'));
        $this->assertSame('attachment; filename="' . $this->getSanitizedFilename($contentInDB->getTitle()) . '.json"', $headers->get('content-disposition'));
        $this->assertSame('UTF-8', $headers->get('content-transfer-encoding'));

        $content = json_decode($client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('id', $content[0]);
        $this->assertArrayHasKey('title', $content[0]);
        $this->assertArrayHasKey('url', $content[0]);
        $this->assertArrayHasKey('is_archived', $content[0]);
        $this->assertArrayHasKey('is_starred', $content[0]);
        $this->assertArrayHasKey('content', $content[0]);
        $this->assertArrayHasKey('mimetype', $content[0]);
        $this->assertArrayHasKey('language', $content[0]);
        $this->assertArrayHasKey('reading_time', $content[0]);
        $this->assertArrayHasKey('domain_name', $content[0]);
        $this->assertArrayHasKey('tags', $content[0]);
        $this->assertArrayHasKey('created_at', $content[0]);
        $this->assertArrayHasKey('updated_at', $content[0]);

        $this->assertSame((int) $contentInDB->isArchived(), $content[0]['is_archived']);
        $this->assertSame((int) $contentInDB->isStarred(), $content[0]['is_starred']);
        $this->assertSame($contentInDB->getTitle(), $content[0]['title']);
        $this->assertSame($contentInDB->getUrl(), $content[0]['url']);
        $this->assertSame([['text' => 'This is my annotation /o/', 'quote' => 'content']], $content[0]['annotations']);
        $this->assertSame($contentInDB->getMimetype(), $content[0]['mimetype']);
        $this->assertSame($contentInDB->getLanguage(), $content[0]['language']);
        $this->assertSame($contentInDB->getReadingtime(), $content[0]['reading_time']);
        $this->assertSame($contentInDB->getDomainname(), $content[0]['domain_name']);
        $this->assertContains('baz', $content[0]['tags']);
        $this->assertContains('foo', $content[0]['tags']);
    }

    public function testJsonExportFromSearch()
    {
        $this->setUpForJsonExportFromSearch();

        $this->logInAs('admin');
        $client = $this->getTestClient();

        ob_start();
        $crawler = $client->request('GET', '/export/search.json?search_entry[term]=entry+search&currentRoute=homepage');
        ob_end_clean();
        $output = $client->getInternalResponse()->getContent();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/json', $headers->get('content-type'));
        $this->assertSame('attachment; filename="Search entry search articles.json"', $headers->get('content-disposition'));
        $this->assertSame('UTF-8', $headers->get('content-transfer-encoding'));

        $content = json_decode($output, true);
        $this->assertCount(1, $content);

        $this->tearDownForJsonExportFromSearch();
    }

    public function testXmlExport()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        // to be sure results are the same
        $contentInDB = $client->getContainer()
            ->get(EntityManagerInterface::class)
            ->getRepository(Entry::class)
            ->createQueryBuilder('e')
            ->leftJoin('e.user', 'u')
            ->where('u.username = :username')->setParameter('username', 'admin')
            ->andWhere('e.isArchived = false')
            ->getQuery()
            ->getArrayResult();

        ob_start();
        $crawler = $client->request('GET', '/export/unread.xml');
        ob_end_clean();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/xml', $headers->get('content-type'));
        $this->assertSame('attachment; filename="Unread articles.xml"', $headers->get('content-disposition'));
        $this->assertSame('UTF-8', $headers->get('content-transfer-encoding'));

        $content = new \SimpleXMLElement($client->getResponse()->getContent());
        $this->assertGreaterThan(0, $content->count());
        $this->assertCount(\count($contentInDB), $content);
        $this->assertNotEmpty('id', (string) $content->entry[0]->id);
        $this->assertNotEmpty('title', (string) $content->entry[0]->title);
        $this->assertNotEmpty('url', (string) $content->entry[0]->url);
        $this->assertNotEmpty('content', (string) $content->entry[0]->content);
        $this->assertNotEmpty('domain_name', (string) $content->entry[0]->domain_name);
        $this->assertNotEmpty('created_at', (string) $content->entry[0]->created_at);
        $this->assertNotEmpty('updated_at', (string) $content->entry[0]->updated_at);
    }

    public function testJsonExportFromSameDomain()
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        ob_start();
        $crawler = $client->request('GET', '/export/same_domain.json?entry=1');
        ob_end_clean();
        $output = $client->getInternalResponse()->getContent();

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $headers = $client->getResponse()->headers;
        $this->assertSame('application/json', $headers->get('content-type'));
        $this->assertSame('attachment; filename="Same domain articles.json"', $headers->get('content-disposition'));
        $this->assertSame('UTF-8', $headers->get('content-transfer-encoding'));

        $content = json_decode($output, true);
        $this->assertCount(4, $content);
    }

    private function setUpForJsonExportFromSearch()
    {
        $client = $this->getTestClient();
        $em = $this->getEntityManager();

        $userRepository = $client->getContainer()
            ->get('wallabag_user.user_repository.test');

        $user = $userRepository->findOneByUserName('admin');
        $this->adminEntry = new Entry($user);
        $this->adminEntry->setUrl('http://0.0.0.0/entry-search-admin');
        $this->adminEntry->setTitle('test title entry search admin');
        $this->adminEntry->setContent('this is my content /o/');
        $em->persist($this->adminEntry);

        $user = $userRepository->findOneByUserName('bob');
        $this->bobEntry = new Entry($user);
        $this->bobEntry->setUrl('http://0.0.0.0/entry-search-bob');
        $this->bobEntry->setTitle('test title entry search bob');
        $this->bobEntry->setContent('this is my content /o/');
        $em->persist($this->bobEntry);

        $em->flush();
    }

    private function tearDownForJsonExportFromSearch()
    {
        $em = $this->getEntityManager();

        $em->remove($em->getReference(Entry::class, $this->adminEntry->getId()));
        $em->remove($em->getReference(Entry::class, $this->bobEntry->getId()));

        $em->flush();
    }

    private function getSanitizedFilename($title)
    {
        $transliterator = \Transliterator::createFromRules(':: Any-Latin; :: Latin-ASCII; :: NFD; :: [:Nonspacing Mark:] Remove; :: NFC;', \Transliterator::FORWARD);

        return preg_replace('/[^A-Za-z0-9\- \']/', '', $transliterator->transliterate($title));
    }

    private function exportToEpub(string $content, ?string $previewPicture = null): array
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $user = $client->getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneByUserName('admin');

        $entry = new Entry($user);
        $entry->setUrl('http://example.com/article');
        $entry->setTitle('article');
        $entry->setContent($content);
        $entry->setPreviewPicture($previewPicture);
        $entry->setLanguage('en');
        $entry->setDomainName('example.com');
        $entry->setMimetype('text/html');
        $entry->setCreatedAt(new \DateTimeImmutable());

        $response = $client->getContainer()
            ->get(EntriesExport::class)
            ->setEntries($entry)
            ->updateTitle('entry')
            ->updateAuthor('entry')
            ->exportAs('epub');

        $epubFilename = tempnam(sys_get_temp_dir(), 'wallabag-epub-');
        file_put_contents($epubFilename, $response->getContent());

        $zip = new \ZipArchive();
        $zip->open($epubFilename);

        $files = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($epubFilename);

        return $files;
    }

    private function getOnePixelPng(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    }
}
