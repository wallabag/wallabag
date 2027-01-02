<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\SiteConfig;

use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Wallabag\ExpressionLanguage\AuthenticatorProvider;
use Wallabag\HttpClient\HostnameDenyList;
use Wallabag\HttpClient\HostnameDenyListHttpClient;
use Wallabag\SiteConfig\LoginFormAuthenticator;
use Wallabag\SiteConfig\SiteConfig;

final class LoginFormAuthenticatorTest extends TestCase
{
    public function testLoginPost(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'example.com',
            'loginUri' => 'http://example.com/login',
            'usernameField' => 'username',
            'passwordField' => 'password',
            'extraFields' => [
                'action' => 'login',
                'foo' => 'bar',
            ],
            'username' => 'johndoe',
            'password' => 'unkn0wn',
        ]);

        $browserResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $browserClient = new MockHttpClient([$browserResponse]);
        $browser = new HttpBrowser($browserClient);

        $requestHtmlFunctionResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $requestHtmlFunctionClient = new MockHttpClient([$requestHtmlFunctionResponse]);
        $authenticatorProvider = new AuthenticatorProvider($requestHtmlFunctionClient);

        $auth = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        $res = $auth->login($siteConfig);

        $this->assertSame($auth, $res);
        $this->assertSame(1, $browserClient->getRequestsCount());
        $this->assertSame('POST', $browserResponse->getRequestMethod());
        $this->assertSame('http://example.com/login', $browserResponse->getRequestUrl());

        parse_str($browserResponse->getRequestOptions()['body'], $submittedFields);
        $this->assertSame([
            'username' => 'johndoe',
            'password' => 'unkn0wn',
            'action' => 'login',
            'foo' => 'bar',
        ], $submittedFields);
    }

    public function testLoginDoesNotRequestBlockedHost(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'example.com',
            'loginUri' => 'https://example.com/login',
            'usernameField' => 'username',
            'passwordField' => 'password',
            'username' => 'johndoe',
            'password' => 'unkn0wn',
        ]);
        $innerClient = new MockHttpClient();
        $browserClient = new HostnameDenyListHttpClient($innerClient, new HostnameDenyList(['example.com']));
        $browser = new HttpBrowser($browserClient);
        $authenticatorProvider = new AuthenticatorProvider(new MockHttpClient());
        $authenticator = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        try {
            $authenticator->login($siteConfig);
            $this->fail('The blocked login request should throw a transport exception.');
        } catch (TransportException $exception) {
            $this->assertSame('Host "example.com" is blocked by WALLABAG_FETCH_BLOCKED_HOSTS.', $exception->getMessage());
        }

        $this->assertSame(0, $innerClient->getRequestsCount());
    }

    public function testLoginDoesNotFollowRedirectToBlockedHost(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'allowed.example',
            'loginUri' => 'https://allowed.example/login',
            'usernameField' => 'username',
            'passwordField' => 'password',
            'username' => 'johndoe',
            'password' => 'unkn0wn',
        ]);
        $innerClient = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['Location: https://blocked.example/private'],
            ]),
            new MockResponse('must not be requested'),
        ]);
        $browserClient = new HostnameDenyListHttpClient($innerClient, new HostnameDenyList(['blocked.example']));
        $browser = new HttpBrowser($browserClient);
        $authenticatorProvider = new AuthenticatorProvider(new MockHttpClient());
        $authenticator = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        try {
            $authenticator->login($siteConfig);
            $this->fail('The blocked login redirect should throw a transport exception.');
        } catch (TransportException $exception) {
            $this->assertSame('Host "blocked.example" is blocked by WALLABAG_FETCH_BLOCKED_HOSTS.', $exception->getMessage());
        }

        $this->assertSame(1, $innerClient->getRequestsCount());
    }

    public function testLoginPostWithExtraFieldsButEmptyHtml(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'example.com',
            'loginUri' => 'http://example.com/login',
            'usernameField' => 'username',
            'passwordField' => 'password',
            'extraFields' => [
                'action' => 'login',
                'foo' => 'bar',
                'security' => '@=xpath(\'substring(//script[contains(text(), "security")]/text(), 112, 10)\', request_html(\'https://aoc.media/\'))',
            ],
            'username' => 'johndoe',
            'password' => 'unkn0wn',
        ]);

        $browserResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $browserClient = new MockHttpClient([$browserResponse]);
        $browser = new HttpBrowser($browserClient);

        $requestHtmlFunctionResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $requestHtmlFunctionClient = new MockHttpClient([$requestHtmlFunctionResponse]);
        $authenticatorProvider = new AuthenticatorProvider($requestHtmlFunctionClient);

        $auth = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        $res = $auth->login($siteConfig);

        $this->assertSame($auth, $res);
        $this->assertSame(1, $browserClient->getRequestsCount());
        $this->assertSame('POST', $browserResponse->getRequestMethod());
        $this->assertSame('http://example.com/login', $browserResponse->getRequestUrl());

        parse_str($browserResponse->getRequestOptions()['body'], $submittedFields);
        $this->assertSame([
            'username' => 'johndoe',
            'password' => 'unkn0wn',
            'action' => 'login',
            'foo' => 'bar',
            'security' => '',
        ], $submittedFields);
    }

    // testing preg_match
    public function testLoginPostWithExtraFieldsWithRegex(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'aoc.media',
            'loginUri' => 'https://aoc.media/wp-admin/admin-ajax.php',
            'usernameField' => 'nom',
            'passwordField' => 'password',
            'extraFields' => [
                'action' => 'login_user',
                'security' => '@=preg_match(\'/security\\\":\\\"([a-z0-9]+)\\\"/si\', request_html(\'https://aoc.media/\'))',
            ],
            'username' => 'johndoe',
            'password' => 'unkn0wn',
        ]);

        $browserResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $browserClient = new MockHttpClient([$browserResponse]);
        $browser = $this->getMockBuilder(HttpBrowser::class)
            ->setConstructorArgs([$browserClient])
            ->getMock();
        $browser->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://aoc.media/wp-admin/admin-ajax.php',
                [
                    'nom' => 'johndoe',
                    'password' => 'unkn0wn',
                    'security' => 'c506c1b8bc',
                    'action' => 'login_user',
                ],
            )
        ;

        $requestHtmlFunctionResponse = $this->createMock(ResponseInterface::class);
        $requestHtmlFunctionResponse->method('getContent')
            ->willReturn(file_get_contents(__DIR__ . '/../../fixtures/aoc.media.html'))
        ;
        $requestHtmlFunctionClient = $this->createMock(HttpClientInterface::class);
        $requestHtmlFunctionClient->method('request')
            ->with(
                'GET',
                'https://aoc.media/',
            )
            ->willReturn($requestHtmlFunctionResponse)
        ;
        $authenticatorProvider = new AuthenticatorProvider($requestHtmlFunctionClient);

        $auth = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        $res = $auth->login($siteConfig);

        $this->assertSame($auth, $res);
    }

    public function testLoginWithBadSiteConfigNotLoggedInData(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'nextinpact.com',
            'loginUri' => 'https://compte.nextinpact.com/Account/Login',
            'usernameField' => 'UserName',
            'username' => 'johndoe',
            'password' => 'unkn0wn',
        ]);

        $browserResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $browserClient = new MockHttpClient([$browserResponse]);
        $browser = new HttpBrowser($browserClient);

        $requestHtmlFunctionResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $requestHtmlFunctionClient = new MockHttpClient([$requestHtmlFunctionResponse]);
        $authenticatorProvider = new AuthenticatorProvider($requestHtmlFunctionClient);

        $auth = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        $loginRequired = $auth->isLoginRequired($siteConfig, file_get_contents(__DIR__ . '/../../fixtures/nextinpact-login.html'));

        $this->assertFalse($loginRequired);
    }

    public function testLoginWithGoodSiteConfigNotLoggedInData(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'nextinpact.com',
            'loginUri' => 'https://compte.nextinpact.com/Account/Login',
            'usernameField' => 'UserName',
            'username' => 'johndoe',
            'password' => 'unkn0wn',
            'notLoggedInXpath' => '//h2[@class="title_reserve_article"]',
        ]);

        $browserResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $browserClient = new MockHttpClient([$browserResponse]);
        $browser = new HttpBrowser($browserClient);

        $requestHtmlFunctionResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $requestHtmlFunctionClient = new MockHttpClient([$requestHtmlFunctionResponse]);
        $authenticatorProvider = new AuthenticatorProvider($requestHtmlFunctionClient);

        $auth = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        $loginRequired = $auth->isLoginRequired($siteConfig, file_get_contents(__DIR__ . '/../../fixtures/nextinpact-article.html'));

        $this->assertTrue($loginRequired);
    }

    public function testLoginPostWithUserAgentHeaderWithData(): void
    {
        $siteConfig = new SiteConfig([
            'host' => 'nextinpact.com',
            'loginUri' => 'https://compte.nextinpact.com/Account/Login',
            'usernameField' => 'UserName',
            'passwordField' => 'Password',
            'username' => 'johndoe',
            'password' => 'unkn0wn',
            'httpHeaders' => [
                'user-agent' => 'Wallabag (Guzzle/5)',
            ],
        ]);

        $browserResponse = new MockResponse('<html></html>', [
            'http_code' => 200,
            'response_headers' => [
                'content-type' => 'text/html',
            ],
        ]);
        $browserClient = new MockHttpClient([$browserResponse]);
        $browser = $this->getMockBuilder(HttpBrowser::class)
            ->setConstructorArgs([$browserClient])
            ->getMock();
        $browser->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://compte.nextinpact.com/Account/Login',
                [
                    'UserName' => 'johndoe',
                    'Password' => 'unkn0wn',
                ],
                [],
                [
                    'HTTP_user-agent' => 'Wallabag (Guzzle/5)',
                ],
            )
        ;

        $requestHtmlFunctionResponse = $this->createMock(ResponseInterface::class);
        $requestHtmlFunctionResponse->method('getContent')
            ->willReturn(file_get_contents(__DIR__ . '/../../fixtures/nextinpact-login.html'))
        ;
        $requestHtmlFunctionClient = $this->createMock(HttpClientInterface::class);
        $requestHtmlFunctionClient->method('request')
            ->with(
                'GET',
                'https://nextinpact.com/',
            )
            ->willReturn($requestHtmlFunctionResponse)
        ;
        $authenticatorProvider = new AuthenticatorProvider($requestHtmlFunctionClient);

        $auth = new LoginFormAuthenticator($browser, $authenticatorProvider, 'Wallabag (Symfony HttpClient/5)');

        $res = $auth->login($siteConfig);

        $this->assertSame($auth, $res);
    }
}
