<?php

namespace Wallabag\Tests\Unit\Event\Subscriber;

use FOS\UserBundle\Security\UserProvider;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Wallabag\Entity\User;
use Wallabag\Event\Subscriber\RemoteUserSubscriber;

final class RemoteUserSubscriberTest extends TestCase
{
    private ?TestHandler $logHandler = null;

    protected function setUp(): void
    {
        $this->logHandler = new TestHandler();
    }

    public function testCopiesHeaderFromTrustedProxy(): void
    {
        $request = $this->dispatch('X-Remote-User', ['10.0.0.0/8'], '10.1.2.3', ['HTTP_X_REMOTE_USER' => ' bob ']);

        $this->assertSame('bob', $request->server->get(RemoteUserSubscriber::SERVER_KEY));
        $this->assertFalse($this->logHandler->hasWarningRecords());
    }

    public function testMatchesHeaderNameCaseInsensitively(): void
    {
        $request = $this->dispatch('x-remote-user', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'bob']);

        $this->assertSame('bob', $request->server->get(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testIgnoresHeaderFromUntrustedAddress(): void
    {
        $request = $this->dispatch('X-Remote-User', ['10.0.0.0/8'], '192.0.2.1', ['HTTP_X_REMOTE_USER' => 'bob']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
        $this->assertTrue($this->logHandler->hasWarningThatContains('untrusted address'));
    }

    public function testIgnoresHeaderWithoutTrustedProxies(): void
    {
        $request = $this->dispatch('X-Remote-User', ['', ' '], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'bob']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testDoesNothingWhenDisabled(): void
    {
        $request = $this->dispatch('', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'bob']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
        $this->assertFalse($this->logHandler->hasWarningRecords());
    }

    public function testIgnoresEmptyHeader(): void
    {
        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => '  ']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testClearsServerVariableSetByTheClient(): void
    {
        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '192.0.2.1', [RemoteUserSubscriber::SERVER_KEY => 'admin']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testClearsServerVariableWhenDisabled(): void
    {
        $request = $this->dispatch('', [], '127.0.0.1', [RemoteUserSubscriber::SERVER_KEY => 'admin']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testIgnoresSubRequests(): void
    {
        $subscriber = new RemoteUserSubscriber('X-Remote-User', ['127.0.0.1'], $this->userProvider(), new Logger('test', [$this->logHandler]));
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REMOTE_USER' => 'bob']);

        $subscriber->onKernelRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST));

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testIgnoresUnknownAccount(): void
    {
        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'nobody']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testIgnoresDisabledAccount(): void
    {
        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'disabled']);

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
        $this->assertTrue($this->logHandler->hasInfoThatContains('disabled account'));
    }

    public function testRunsBeforeTheFirewall(): void
    {
        $this->assertGreaterThan(8, RemoteUserSubscriber::getSubscribedEvents()['kernel.request'][1]);
    }

    /**
     * @param array<string>         $trustedProxies
     * @param array<string, string> $server
     */
    private function dispatch(string $header, array $trustedProxies, string $remoteAddress, array $server): Request
    {
        $subscriber = new RemoteUserSubscriber($header, $trustedProxies, $this->userProvider(), new Logger('test', [$this->logHandler]));
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $remoteAddress] + $server);

        $subscriber->onKernelRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    /**
     * Knows "bob" (enabled) and "disabled".
     */
    private function userProvider(): UserProvider
    {
        $provider = $this->createStub(UserProvider::class);
        $provider->method('loadUserByIdentifier')->willReturnCallback(static function (string $identifier): UserInterface {
            if (!\in_array($identifier, ['bob', 'disabled'], true)) {
                throw new UserNotFoundException();
            }

            $user = new User();
            $user->setUsername($identifier);
            $user->setEnabled('bob' === $identifier);

            return $user;
        });

        return $provider;
    }
}
