<?php

namespace Tests\Wallabag\ImportBundle\Import;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\UnitOfWork;
use OldSound\RabbitMqBundle\RabbitMq\ProducerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Wallabag\CoreBundle\Helper\ContentProxy;
use Wallabag\CoreBundle\Helper\TagsAssigner;
use Wallabag\CoreBundle\Repository\EntryRepository;
use Wallabag\ImportBundle\Import\AbstractImport;
use Wallabag\UserBundle\Entity\User;

trait QueuedImportTrait
{
    public static function markAsReadProvider(): iterable
    {
        yield 'disabled' => [false];
        yield 'enabled' => [true];
    }

    /**
     * Queue the file, then import the queued entries like the consumer does.
     *
     * @param class-string<AbstractImport> $importClass
     *
     * @return array<string, bool> Archived state by URL
     */
    private function importThroughQueue(string $importClass, string $file, bool $markAsRead): array
    {
        $queue = [];
        $producer = $this->createMock(ProducerInterface::class);
        $producer
            ->method('publish')
            ->willReturnCallback(static function (string $message) use (&$queue): void {
                $queue[] = $message;
            });

        $import = $this->createImport($importClass);
        $import->setProducer($producer);
        $import
            ->setMarkAsRead($markAsRead)
            ->setFilepath(__DIR__ . '/../fixtures/' . $file)
            ->import();

        $consumerImport = $this->createImport($importClass);

        $states = [];
        foreach ($queue as $message) {
            $entry = $consumerImport->parseEntry(json_decode($message, true));
            $states[$entry->getUrl()] = (bool) $entry->isArchived();
        }

        return $states;
    }

    /**
     * @param class-string<AbstractImport> $importClass
     * @param (EntityManager&MockObject)|null $em
     */
    private function createImport(string $importClass, ?EntityManager $em = null): AbstractImport
    {
        $entryRepository = $this->createMock(EntryRepository::class);
        $entryRepository
            ->method('findByUrlAndUserId')
            ->willReturn(false);

        $uow = $this->createMock(UnitOfWork::class);
        $uow
            ->method('getScheduledEntityInsertions')
            ->willReturn([]);

        $em = $em ?? $this->createMock(EntityManager::class);
        $em
            ->method('getRepository')
            ->willReturn($entryRepository);
        $em
            ->method('getUnitOfWork')
            ->willReturn($uow);

        $import = new $importClass(
            $em,
            $this->createMock(ContentProxy::class),
            $this->createMock(TagsAssigner::class),
            $this->createMock(EventDispatcher::class),
            new NullLogger(),
        );
        $import->setUser(new User());

        return $import;
    }
}
