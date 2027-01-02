<?php

namespace Wallabag\Tests\Unit\Consumer;

use Doctrine\ORM\EntityManagerInterface;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Wallabag\Consumer\AMQPOpmlConsumer;
use Wallabag\Consumer\RedisOpmlConsumer;
use Wallabag\Entity\User;
use Wallabag\Import\OpmlImport;
use Wallabag\Repository\UserRepository;

final class OpmlConsumerTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;

    private UserRepository&MockObject $userRepository;

    private OpmlImport&MockObject $opmlImport;

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->opmlImport = $this->createMock(OpmlImport::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testAmqpValidMessageCallsImportSingleFeedAndReturnsTrue(): void
    {
        $user = $this->createMock(User::class);
        $this->userRepository->expects(self::once())->method('find')->with(12)->willReturn($user);
        $this->opmlImport->expects(self::once())
            ->method('importSingleFeed')
            ->with($user, 'https://example.com/feed.xml', 'Example Feed', true)
            ->willReturn(true);
        $this->entityManager->expects(self::once())->method('clear');

        $consumer = new AMQPOpmlConsumer($this->entityManager, $this->userRepository, $this->opmlImport, $this->logger);
        $msg = new AMQPMessage(json_encode([
            'userId' => 12,
            'url' => 'https://example.com/feed.xml',
            'title' => 'Example Feed',
            'automatic' => true,
        ], \JSON_THROW_ON_ERROR));

        self::assertTrue($consumer->execute($msg));
    }

    public function testRedisValidMessageCallsImportSingleFeedAndReturnsTrue(): void
    {
        $user = $this->createMock(User::class);
        $this->userRepository->expects(self::once())->method('find')->with(5)->willReturn($user);
        $this->opmlImport->expects(self::once())
            ->method('importSingleFeed')
            ->with($user, 'https://example.com/atom.xml', 'Atom Feed', false)
            ->willReturn(true);
        $this->entityManager->expects(self::once())->method('clear');

        $consumer = new RedisOpmlConsumer($this->entityManager, $this->userRepository, $this->opmlImport, $this->logger);
        $payload = json_encode([
            'userId' => 5,
            'url' => 'https://example.com/atom.xml',
            'title' => 'Atom Feed',
            'automatic' => false,
        ], \JSON_THROW_ON_ERROR);

        self::assertTrue($consumer->manage($payload));
        self::assertFalse($consumer->isStopJob($payload));
        self::assertTrue($consumer->isMyJob($payload));
    }

    public function testUnknownUserLogsWarningAndReturnsTrue(): void
    {
        $this->userRepository->expects(self::once())->method('find')->with(999)->willReturn(null);
        $this->opmlImport->expects(self::never())->method('importSingleFeed');
        $this->logger->expects(self::once())->method('warning');

        $consumer = new AMQPOpmlConsumer($this->entityManager, $this->userRepository, $this->opmlImport, $this->logger);
        $msg = new AMQPMessage('{"userId":999,"url":"https://example.com/feed.xml","title":"Example","automatic":false}');

        self::assertTrue($consumer->execute($msg));
    }

    public function testInvalidPayloadLogsWarningAndReturnsTrue(): void
    {
        $this->userRepository->expects(self::never())->method('find');
        $this->opmlImport->expects(self::never())->method('importSingleFeed');
        $this->logger->expects(self::once())->method('warning');

        $consumer = new RedisOpmlConsumer($this->entityManager, $this->userRepository, $this->opmlImport, $this->logger);

        self::assertTrue($consumer->manage('{invalid-json'));
    }
}
