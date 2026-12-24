<?php

declare(strict_types=1);

namespace Wallabag\Tests\Integration\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Wallabag\Command\ReloadEntryCommand;
use Wallabag\Entity\Entry;
use Wallabag\Helper\ContentProxy;
use Wallabag\Repository\EntryRepository;
use Wallabag\Repository\UserRepository;
use Wallabag\Tests\Integration\WallabagKernelTestCase;

class ReloadEntryCommandTest extends WallabagKernelTestCase
{
    public $url = 'https://www.lemonde.fr/pixels/article/2015/03/28/plongee-dans-l-univers-d-ingress-le-jeu-de-google-aux-frontieres-du-reel_4601155_4408996.html';

    /**
     * @var Entry
     */
    public $adminEntry;

    /**
     * @var Entry
     */
    public $bobEntry;

    /**
     * @var Entry
     */
    public $bobParsedEntry;

    /**
     * @var Entry
     */
    public $bobNotParsedEntry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminEntry = new Entry($this->getUser('admin'));
        $this->adminEntry->setUrl($this->url);
        $this->adminEntry->setTitle('title foo');
        $this->adminEntry->setContent('');
        $this->getEntityManager()->persist($this->adminEntry);

        $bob = $this->getUser('bob');
        $this->bobEntry = new Entry($bob);
        $this->bobEntry->setUrl($this->url);
        $this->bobEntry->setTitle('title foo');
        $this->bobEntry->setContent('');
        $this->getEntityManager()->persist($this->bobEntry);

        $this->bobParsedEntry = new Entry($bob);
        $this->bobParsedEntry->setUrl($this->url);
        $this->bobParsedEntry->setTitle('title foo');
        $this->bobParsedEntry->setContent('');
        $this->getEntityManager()->persist($this->bobParsedEntry);

        $this->bobNotParsedEntry = new Entry($bob);
        $this->bobNotParsedEntry->setUrl($this->url);
        $this->bobNotParsedEntry->setTitle('title foo');
        $this->bobNotParsedEntry->setContent('');
        $this->bobNotParsedEntry->setNotParsed(true);
        $this->getEntityManager()->persist($this->bobNotParsedEntry);

        $this->getEntityManager()->flush();
    }

    /**
     * @group NetworkCalls
     */
    public function testRunReloadEntryCommand(): void
    {
        $application = $this->createApplication();

        $command = $application->find('wallabag:entry:reload');
        $tester = new CommandTester($command);
        $tester->execute([], [
            'interactive' => false,
        ]);

        $reloadedEntries = static::getContainer()
            ->get(EntryRepository::class)
            ->findById([$this->adminEntry->getId(), $this->bobEntry->getId()]);

        foreach ($reloadedEntries as $reloadedEntry) {
            $this->assertNotEmpty($reloadedEntry->getContent());
        }

        $this->assertStringContainsString('Done', $tester->getDisplay());
    }

    /**
     * @group NetworkCalls
     */
    public function testRunReloadEntryWithUsernameCommand(): void
    {
        $application = $this->createApplication();

        $command = $application->find('wallabag:entry:reload');
        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'admin',
        ], [
            'interactive' => false,
        ]);

        $entryRepository = static::getContainer()->get(EntryRepository::class);

        $reloadedAdminEntry = $entryRepository->find($this->adminEntry->getId());
        \assert($reloadedAdminEntry instanceof Entry);
        $this->assertNotEmpty($reloadedAdminEntry->getContent());

        $reloadedBobEntry = $entryRepository->find($this->bobEntry->getId());
        \assert($reloadedBobEntry instanceof Entry);
        $this->assertEmpty($reloadedBobEntry->getContent());

        $this->assertStringContainsString('Done', $tester->getDisplay());
    }

    public function testRunReloadEntryWithNotParsedOption(): void
    {
        $application = $this->createApplication();

        $command = $application->find('wallabag:entry:reload');
        $tester = new CommandTester($command);
        $tester->execute([
            '--only-not-parsed' => true,
        ]);

        $entryRepository = static::getContainer()->get(EntryRepository::class);

        $reloadedBobParsedEntry = $entryRepository->find($this->bobParsedEntry->getId());
        \assert($reloadedBobParsedEntry instanceof Entry);
        $this->assertEmpty($reloadedBobParsedEntry->getContent());

        $reloadedBobNotParsedEntry = $entryRepository->find($this->bobNotParsedEntry->getId());
        \assert($reloadedBobNotParsedEntry instanceof Entry);
        $this->assertNotEmpty($reloadedBobNotParsedEntry->getContent());

        $this->assertStringContainsString('Done', $tester->getDisplay());
    }

    /**
     * @group NetworkCalls
     */
    public function testRunReloadEntryWithNotParsedOptionAndUsername(): void
    {
        $this->adminEntry->setNotParsed(true);
        $this->getEntityManager()->flush();

        $application = $this->createApplication();

        $command = $application->find('wallabag:entry:reload');
        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'bob',
            '--only-not-parsed' => true,
        ], [
            'interactive' => false,
        ]);

        $entryRepository = static::getContainer()->get(EntryRepository::class);

        $adminEntry = $entryRepository->find($this->adminEntry->getId());
        \assert($adminEntry instanceof Entry);
        $this->assertEmpty($adminEntry->getContent());

        $bobParsedEntry = $entryRepository->find($this->bobParsedEntry->getId());
        \assert($bobParsedEntry instanceof Entry);
        $this->assertEmpty($bobParsedEntry->getContent());

        $reloadedBobNotParsedEntry = $entryRepository->find($this->bobNotParsedEntry->getId());
        \assert($reloadedBobNotParsedEntry instanceof Entry);
        $this->assertNotEmpty($reloadedBobNotParsedEntry->getContent());

        $this->assertStringContainsString("You're going to reload 1 entries", $tester->getDisplay());
    }

    public function testRunReloadEntrySkipsEntryRemovedBeforeItIsLoaded(): void
    {
        $container = static::getContainer();
        $entryRepository = $container->get(EntryRepository::class);
        $missingEntryId = -1;

        $stubEntryRepository = $this->createMock(EntryRepository::class);
        $stubEntryRepository->method('findAllEntriesIdByUserIdAndNotParsed')
            ->willReturn([$missingEntryId, $this->bobNotParsedEntry->getId()]);
        $stubEntryRepository->method('find')
            ->willReturnCallback(static fn ($id) => $missingEntryId === $id ? null : $entryRepository->find($id));

        $command = new ReloadEntryCommand(
            $stubEntryRepository,
            $container->get(UserRepository::class),
            $container->get(EntityManagerInterface::class),
            $container->get(ContentProxy::class),
            $container->get(EventDispatcherInterface::class),
        );

        $tester = new CommandTester($command);
        $exitCode = $tester->execute([
            '--only-not-parsed' => true,
        ], [
            'interactive' => false,
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);

        $reloadedBobNotParsedEntry = $entryRepository->find($this->bobNotParsedEntry->getId());
        \assert($reloadedBobNotParsedEntry instanceof Entry);
        $this->assertNotEmpty($reloadedBobNotParsedEntry->getContent());

        $this->assertStringContainsString('Done', $tester->getDisplay());
    }

    public function testRunReloadEntryWithoutEntryCommand(): void
    {
        $application = $this->createApplication();

        $command = $application->find('wallabag:entry:reload');
        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'empty',
        ], [
            'interactive' => false,
        ]);

        $this->assertStringContainsString('No entry to reload', $tester->getDisplay());
        $this->assertStringNotContainsString('Done', $tester->getDisplay());
    }
}
