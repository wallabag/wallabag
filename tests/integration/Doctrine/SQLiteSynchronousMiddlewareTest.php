<?php

declare(strict_types=1);

namespace Wallabag\Tests\Integration\Doctrine;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Persistence\ManagerRegistry;
use Wallabag\Tests\Integration\WallabagKernelTestCase;

final class SQLiteSynchronousMiddlewareTest extends WallabagKernelTestCase
{
    public function testDefaultConnectionUsesExtraSynchronousMode(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The pdo_sqlite extension is required.');
        }

        $connection = self::getContainer()->get(ManagerRegistry::class)->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SqlitePlatform) {
            self::markTestSkipped('The default database is not SQLite.');
        }

        self::assertSame(3, (int) $connection->fetchOne('PRAGMA synchronous'));
    }
}
