<?php

namespace Wallabag\Tests\Unit\Repository;

use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Wallabag\Entity\Entry;
use Wallabag\Repository\EntryRepository;

class EntryRepositoryTest extends TestCase
{
    public function testFindEntriesNormalizesTagLabels(): void
    {
        $createdQueryBuilders = [];

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConfiguration')
            ->willReturn(new Configuration());
        $em->method('getClassMetadata')
            ->with(Entry::class)
            ->willReturn(new ClassMetadata(Entry::class));
        $em->method('getExpressionBuilder')
            ->willReturn(new Expr());
        $em->method('createQuery')
            ->willReturnCallback(static fn (string $dql = '') => (new Query($em))->setDQL($dql));
        $em->method('createQueryBuilder')
            ->willReturnCallback(static function () use ($em, &$createdQueryBuilders): QueryBuilder {
                $qb = new QueryBuilder($em);
                $createdQueryBuilders[] = $qb;

                return $qb;
            });

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')
            ->with(Entry::class)
            ->willReturn($em);

        $repository = new EntryRepository($registry);
        $repository->findEntries(
            userId: 1,
            tags: 'Reading,  Été , , Item1,',
        );

        $this->assertNotEmpty($createdQueryBuilders);
        $mainQb = $createdQueryBuilders[0];

        $labelParams = [];
        foreach ($mainQb->getParameters() as $parameter) {
            if (str_starts_with($parameter->getName(), 'label')) {
                $labelParams[$parameter->getName()] = $parameter->getValue();
            }
        }

        $this->assertSame([
            'label0' => 'reading',
            'label1' => 'été',
            'label3' => 'item1',
        ], $labelParams);
    }
}
