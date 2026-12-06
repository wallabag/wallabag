<?php

declare(strict_types=1);

namespace Wallabag\Tests\Integration\Command\Import;

use M6Web\Component\RedisMock\RedisMockFactory;
use Predis\Client;
use Symfony\Component\Config\Definition\Exception\Exception;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Wallabag\Tests\Integration\WallabagKernelTestCase;

class RedisWorkerCommandTest extends WallabagKernelTestCase
{
    public function testRunRedisWorkerCommandWithoutArguments(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Not enough arguments (missing: "serviceName")');

        $application = $this->createApplication();

        $command = $application->find('wallabag:import:redis-worker');

        $tester = new CommandTester($command);
        $tester->execute([]);
    }

    public function testRunRedisWorkerCommandWithBadService(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('No queue or consumer found for service name');

        $application = $this->createApplication();

        $command = $application->find('wallabag:import:redis-worker');

        $tester = new CommandTester($command);
        $tester->execute([
            'serviceName' => 'YOMONSERVICE',
        ]);
    }

    public function testRunRedisWorkerCommand(): void
    {
        $application = $this->createApplication();

        $factory = new RedisMockFactory();
        $redisMock = $factory->getAdapter(Client::class, true);

        $application->getKernel()->getContainer()->set(Client::class, $redisMock);

        // put a fake message in the queue so the worker will stop after reading that message
        // instead of waiting for others
        $redisMock->lpush('wallabag.import.readability', '{}');

        $command = $application->find('wallabag:import:redis-worker');

        $tester = new CommandTester($command);
        $tester->execute([
            'serviceName' => 'readability',
            '--maxIterations' => 1,
        ]);

        $this->assertStringContainsString('Worker started at', $tester->getDisplay());
        $this->assertStringContainsString('Waiting for message', $tester->getDisplay());
    }
}
