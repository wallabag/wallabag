<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Event\Listener;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Wallabag\Event\Listener\AuthenticationFailureListener;

final class AuthenticationFailureListenerTest extends TestCase
{
    private ?RequestStack $requestStack = null;

    private ?TestHandler $logHandler = null;

    private ?EventDispatcher $dispatcher = null;

    protected function setUp(): void
    {
        $request = Request::create('/');
        $request->request->set('_username', 'admin');

        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);

        $this->logHandler = new TestHandler();
        $logger = new Logger('test', [$this->logHandler]);

        $listener = new AuthenticationFailureListener(
            $this->requestStack,
            $logger,
        );

        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber($listener);
    }

    public function testOnAuthenticationFailure(): void
    {
        $authenticator = $this->createStub(AuthenticatorInterface::class);

        $exception = $this->createStub(AuthenticationException::class);

        $event = new LoginFailureEvent($exception, $authenticator, $this->requestStack->getMainRequest(), null, 'main', null);

        $this->dispatcher->dispatch($event);

        $records = $this->logHandler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('Authentication failure for user "admin", from IP "127.0.0.1", with UA: "Symfony".', $records[0]['message']);
    }
}
