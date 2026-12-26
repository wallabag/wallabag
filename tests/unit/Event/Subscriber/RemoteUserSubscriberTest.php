<?php

namespace Wallabag\Tests\Unit\Event\Subscriber;

use FOS\UserBundle\Model\UserInterface;
use FOS\UserBundle\Model\UserManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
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

    /**
     * @dataProvider provideTrustedProxiesForIpv4MappedAddress
     */
    public function testCopiesHeaderFromIpv4MappedAddress(string $trustedProxy): void
    {
        $request = $this->dispatch('X-Remote-User', [$trustedProxy], '::ffff:10.1.2.3', ['HTTP_X_REMOTE_USER' => 'bob']);

        $this->assertSame('bob', $request->server->get(RemoteUserSubscriber::SERVER_KEY));
        $this->assertFalse($this->logHandler->hasWarningRecords());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTrustedProxiesForIpv4MappedAddress(): iterable
    {
        yield 'IPv4 address' => ['10.1.2.3'];
        yield 'IPv4 range' => ['10.0.0.0/8'];
        yield 'IPv4-mapped IPv6 address' => ['::ffff:10.1.2.3'];
        yield 'IPv4-mapped IPv6 range' => ['::ffff:10.0.0.0/104'];
    }

    public function testCopiesHeaderFromIpv6TrustedProxy(): void
    {
        $request = $this->dispatch('X-Remote-User', ['fd00:244::/56'], 'fd00:244:0:4::b029', ['HTTP_X_REMOTE_USER' => 'bob']);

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
        $subscriber = new RemoteUserSubscriber('X-Remote-User', ['127.0.0.1'], $this->userManager(), $this->firewallMap(), new Logger('test', [$this->logHandler]));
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

    public function testLooksUpAccountByUsernameOnly(): void
    {
        $userManager = $this->createMock(UserManagerInterface::class);
        $userManager->expects(self::once())->method('findUserByUsername')->with('shared@wallabag.org')->willReturn($this->createUser('shared@wallabag.org', 'first@wallabag.org'));
        $userManager->expects(self::never())->method('findUserByEmail');
        $userManager->expects(self::never())->method('findUserByUsernameOrEmail');

        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'shared@wallabag.org'], $userManager);

        $this->assertSame('shared@wallabag.org', $request->server->get(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testSkipsRequestsOutsideTheMainFirewallWithoutLookingUpAccount(): void
    {
        $userManager = $this->createMock(UserManagerInterface::class);
        $userManager->expects(self::never())->method('findUserByUsername');
        $userManager->expects(self::never())->method('findUserByEmail');
        $userManager->expects(self::never())->method('findUserByUsernameOrEmail');

        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'bob'], $userManager, $this->firewallMap('api'));

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testSkipsRequestsWithoutFirewallConfigurationWithoutLookingUpAccount(): void
    {
        $userManager = $this->createMock(UserManagerInterface::class);
        $userManager->expects(self::never())->method('findUserByUsername');
        $userManager->expects(self::never())->method('findUserByEmail');
        $userManager->expects(self::never())->method('findUserByUsernameOrEmail');

        $request = $this->dispatch('X-Remote-User', ['127.0.0.1'], '127.0.0.1', ['HTTP_X_REMOTE_USER' => 'bob'], $userManager, $this->firewallMap(null));

        $this->assertFalse($request->server->has(RemoteUserSubscriber::SERVER_KEY));
    }

    public function testRunsBeforeTheFirewall(): void
    {
        $this->assertGreaterThan(8, RemoteUserSubscriber::getSubscribedEvents()['kernel.request'][1]);
    }

    /**
     * @param array<string>         $trustedProxies
     * @param array<string, string> $server
     */
    private function dispatch(
        string $header,
        array $trustedProxies,
        string $remoteAddress,
        array $server,
        ?UserManagerInterface $userManager = null,
        ?FirewallMap $firewallMap = null,
    ): Request {
        $subscriber = new RemoteUserSubscriber(
            $header,
            $trustedProxies,
            $userManager ?? $this->userManager(),
            $firewallMap ?? $this->firewallMap(),
            new Logger('test', [$this->logHandler]),
        );
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $remoteAddress] + $server);

        $subscriber->onKernelRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    private function firewallMap(?string $name = 'main'): FirewallMap
    {
        $map = $this->createStub(FirewallMap::class);
        $map->method('getFirewallConfig')->willReturn(null === $name ? null : new FirewallConfig($name, 'security.user_checker'));

        return $map;
    }

    /**
     * Knows "bob" (enabled) and "disabled".
     */
    private function userManager(): UserManagerInterface
    {
        $byUsername = [
            'bob' => $this->createUser('bob', 'bobby@wallabag.org'),
            'disabled' => $this->createUser('disabled', 'disabled@wallabag.org', false),
        ];

        $provider = $this->createStub(UserManagerInterface::class);
        $provider->method('findUserByUsername')->willReturnCallback(static fn (string $identifier): ?UserInterface => $byUsername[strtolower($identifier)] ?? null);

        return $provider;
    }

    private function createUser(string $username, string $email, bool $enabled = true): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setEmail($email);
        $user->setEnabled($enabled);

        return $user;
    }
}
