<?php

namespace Tests\Wallabag\ImportBundle\Import;

use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Tests\Wallabag\CoreBundle\WallabagCoreTestCase;
use Wallabag\CoreBundle\Entity\Tag;
use Wallabag\CoreBundle\Entity\TaggingRule;
use Wallabag\CoreBundle\Helper\ContentProxy;
use Wallabag\CoreBundle\Helper\TagsAssigner;
use Wallabag\ImportBundle\Import\PinboardImport;
use Wallabag\UserBundle\Entity\User;

class ImportTagsTest extends WallabagCoreTestCase
{
    private string $filepath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filepath = (string) tempnam(sys_get_temp_dir(), 'wallabag');
    }

    protected function tearDown(): void
    {
        unlink($this->filepath);

        parent::tearDown();
    }

    public function testNewTagFromFileAndRuleIsCreatedOnce()
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUserName('empty');

        $rule = new TaggingRule();
        $rule->setRule('title matches "rule link"');
        $rule->setTags(['Shared']);
        $user->getConfig()->addTaggingRule($rule);
        $em->persist($rule);

        // odd links get the tag from the file, even links from the rule
        $links = array_map(static fn (int $i): array => [
            'href' => 'http://0.0.0.0/link-' . $i,
            'description' => (0 === $i % 2 ? 'Rule link ' : 'Link ') . $i,
            'time' => '2016-10-26T10:29:43Z',
            'toread' => 'no',
            'tags' => 0 === $i % 2 ? '' : 'shared',
        ], range(1, 25));
        file_put_contents($this->filepath, json_encode($links));

        $import = new PinboardImport(
            $em,
            static::$container->get(ContentProxy::class),
            static::$container->get(TagsAssigner::class),
            new EventDispatcher(),
            new NullLogger()
        );
        $import->setUser($user);
        $import->setDisableContentUpdate(true);
        $import->setFilepath($this->filepath);

        $this->assertTrue($import->import());

        // 25 entries are flushed in two batches, they all share one tag
        $tags = $em
            ->createQuery('SELECT t.id, COUNT(e.id) AS nbEntries FROM ' . Tag::class . ' t LEFT JOIN t.entries e WHERE t.label = :label GROUP BY t.id')
            ->setParameter('label', 'shared')
            ->getArrayResult();

        $this->assertSame([25], array_map('intval', array_column($tags, 'nbEntries')));
    }
}
