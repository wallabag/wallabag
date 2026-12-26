<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Doctrine;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Wallabag\Doctrine\SQLiteSynchronousMiddleware;

final class SQLiteSynchronousMiddlewareTest extends TestCase
{
    public function testDoesNotWrapOtherDrivers(): void
    {
        $driver = new MySQLDriver();

        self::assertSame($driver, (new SQLiteSynchronousMiddleware())->wrap($driver));
    }

    public function testExtraSynchronousModeIsAppliedAfterReconnect(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The pdo_sqlite extension is required.');
        }

        $configuration = new Configuration();
        $configuration->setMiddlewares([new SQLiteSynchronousMiddleware()]);

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $configuration);

        self::assertSame(3, (int) $connection->fetchOne('PRAGMA synchronous'));

        $connection->close();

        self::assertSame(3, (int) $connection->fetchOne('PRAGMA synchronous'));
    }
}
