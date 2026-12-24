<?php

namespace Wallabag\Tests\Unit\Event\Listener;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Wallabag\Event\Listener\AuthenticationFailureListener;

final class AuthenticationFailureListenerTest extends TestCase
{
    public function testOnAuthenticationFailure(): void
    {
        $request = Request::create('/');
        $request->request->set('_username', 'admin');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $logHandler = new TestHandler();
        $listener = new AuthenticationFailureListener($requestStack, new Logger('test', [$logHandler]));
        $listener->onAuthenticationFailure();

        $records = $logHandler->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('Authentication failure for user "admin", from IP "127.0.0.1", with UA: "Symfony".', $records[0]['message']);
    }
}
