<?php

namespace Tests\Wallabag\CoreBundle\Doctrine;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Tests\Wallabag\CoreBundle\WallabagCoreTestCase;
use Wallabag\CoreBundle\Doctrine\SQLiteSynchronousMiddleware;

class SQLiteSynchronousMiddlewareTest extends WallabagCoreTestCase
{
    public function testDoesNotWrapOtherDrivers()
    {
        $driver = new MySQLDriver();

        $this->assertSame($driver, (new SQLiteSynchronousMiddleware())->wrap($driver));
    }

    public function testExtraSynchronousModeIsAppliedAfterReconnect()
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required.');
        }

        $configuration = new Configuration();
        $configuration->setMiddlewares([new SQLiteSynchronousMiddleware()]);

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $configuration);

        $this->assertSame(3, (int) $connection->fetchOne('PRAGMA synchronous'));

        $connection->close();

        $this->assertSame(3, (int) $connection->fetchOne('PRAGMA synchronous'));
    }

    public function testDefaultConnectionUsesExtraSynchronousMode()
    {
        $connection = $this->getTestClient()->getContainer()->get('doctrine')->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SqlitePlatform) {
            $this->markTestSkipped('The default database is not SQLite.');
        }

        $this->assertSame(3, (int) $connection->fetchOne('PRAGMA synchronous'));
    }
}
