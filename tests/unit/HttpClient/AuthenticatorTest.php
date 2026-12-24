<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\HttpClient;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Wallabag\HttpClient\Authenticator;
use Wallabag\SiteConfig\ArraySiteConfigBuilder;
use Wallabag\SiteConfig\LoginFormAuthenticator;
use Wallabag\SiteConfig\SiteConfig;

final class AuthenticatorTest extends TestCase
{
    public function testLoginIfRequiredNotRequired(): void
    {
        $authenticator = $this->createStub(LoginFormAuthenticator::class);

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $logger = new Logger('foo');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $subscriber->setLogger($logger);

        $login = $subscriber->loginIfRequired('http://www.example.com');

        $this->assertFalse($login);

        $records = $handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('loginIfRequired> will not require login', $records[0]['message']);
    }

    public function testLoginIfRequiredWithNotLoggedInUser(): void
    {
        $authenticator = $this->createMock(LoginFormAuthenticator::class);

        $authenticator->expects($this->once())
            ->method('isLoggedIn')
            ->willReturn(false);

        $authenticator->expects($this->once())
            ->method('login');

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [
                'requiresLogin' => true,
            ],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $logger = new Logger('foo');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $subscriber->setLogger($logger);

        $login = $subscriber->loginIfRequired('http://www.example.com');

        $this->assertTrue($login);

        $records = $handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('loginIfRequired> user is not logged in, attach authenticator', $records[0]['message']);
    }

    public function testLoginIfRequiredLogsInWithResolvedSiteConfig(): void
    {
        $authenticator = $this->createMock(LoginFormAuthenticator::class);

        $authenticator->expects($this->once())
            ->method('isLoggedIn')
            ->willReturnCallback(static function (SiteConfig $siteConfig): bool {
                self::assertSame('example.com', $siteConfig->getHost());
                self::assertSame('http://example.com/login', $siteConfig->getLoginUri());

                return false;
            });

        $authenticator->expects($this->once())
            ->method('login')
            ->with($this->callback(static function (SiteConfig $siteConfig): bool {
                self::assertSame('example.com', $siteConfig->getHost());
                self::assertSame('johndoe', $siteConfig->getUsername());
                self::assertSame('unkn0wn', $siteConfig->getPassword());

                return true;
            }));

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [
                'requiresLogin' => true,
                'loginUri' => 'http://example.com/login',
                'username' => 'johndoe',
                'password' => 'unkn0wn',
            ],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $this->assertTrue($subscriber->loginIfRequired('http://www.example.com/article'));
    }

    public function testLoginIfRequestedNotRequired(): void
    {
        $authenticator = $this->createStub(LoginFormAuthenticator::class);

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $logger = new Logger('foo');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $subscriber->setLogger($logger);

        $response = $this->createMock(ResponseInterface::class);

        $response->expects($this->once())
            ->method('getInfo')
            ->with('url')
            ->willReturn('http://www.example.com');

        $login = $subscriber->loginIfRequested($response);

        $this->assertFalse($login);

        $records = $handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('loginIfRequested> will not require login', $records[0]['message']);
    }

    public function testLoginIfRequestedNotRequested(): void
    {
        $authenticator = $this->createMock(LoginFormAuthenticator::class);

        $authenticator->expects($this->once())
            ->method('isLoginRequired')
            ->willReturn(false);

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [
                'requiresLogin' => true,
                'notLoggedInXpath' => '//html',
            ],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $logger = new Logger('foo');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $subscriber->setLogger($logger);

        $response = $this->createMock(ResponseInterface::class);

        $response->expects($this->once())
            ->method('getInfo')
            ->with('url')
            ->willReturn('http://www.example.com');

        $response->expects($this->once())
            ->method('getContent')
            ->willReturn('<html><body/></html>');

        $login = $subscriber->loginIfRequested($response);

        $this->assertFalse($login);

        $records = $handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('loginIfRequested> retry with login not required', $records[0]['message']);
    }

    public function testLoginIfRequestedRequested(): void
    {
        $authenticator = $this->createMock(LoginFormAuthenticator::class);

        $authenticator->expects($this->once())
            ->method('isLoginRequired')
            ->willReturn(true);

        $authenticator->expects($this->once())
            ->method('login');

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [
                'requiresLogin' => true,
                'notLoggedInXpath' => '//html',
            ],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $logger = new Logger('foo');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $subscriber->setLogger($logger);

        $response = $this->createMock(ResponseInterface::class);

        $response->expects($this->once())
            ->method('getInfo')
            ->with('url')
            ->willReturn('http://www.example.com');

        $response->expects($this->once())
            ->method('getContent')
            ->willReturn('<html><body/></html>');

        $login = $subscriber->loginIfRequested($response);

        $this->assertTrue($login);

        $records = $handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('loginIfRequested> retry with login required', $records[0]['message']);
    }

    public function testLoginIfRequestedRedirect(): void
    {
        $authenticator = $this->createStub(LoginFormAuthenticator::class);

        $builder = new ArraySiteConfigBuilder([
            'example.com' => [
                'requiresLogin' => true,
                'notLoggedInXpath' => '//html',
            ],
        ]);
        $subscriber = new Authenticator($builder, $authenticator);

        $logger = new Logger('foo');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $subscriber->setLogger($logger);

        $response = $this->createMock(ResponseInterface::class);

        $response->expects($this->once())
            ->method('getInfo')
            ->with('url')
            ->willReturn('http://www.example.com');

        $response->expects($this->once())
            ->method('getContent')
            ->willReturn('');

        $login = $subscriber->loginIfRequested($response);

        $this->assertFalse($login);

        $records = $handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('loginIfRequested> empty body, ignoring', $records[0]['message']);
    }
}
