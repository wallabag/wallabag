<?php

namespace Wallabag\Tests\Unit\Security;

use OAuth2\OAuth2;
use OAuth2\OAuth2AuthenticateException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Wallabag\Entity\Api\AccessToken;
use Wallabag\Entity\User;
use Wallabag\Security\OAuthAuthenticator;

final class OAuthAuthenticatorTest extends TestCase
{
    public function testSupportsOnlyRequestsWithBearerToken(): void
    {
        $oauthServer = $this->createMock(OAuth2::class);
        $oauthServer->method('getBearerToken')->willReturnOnConsecutiveCalls('token', null);
        $authenticator = new OAuthAuthenticator($oauthServer);

        $this->assertTrue($authenticator->supports(new Request()));
        $this->assertFalse($authenticator->supports(new Request()));
    }

    public function testAuthenticatesTokenOwner(): void
    {
        $user = new User();
        $user->setUsername('bob');
        $accessToken = new AccessToken();
        $accessToken->setUser($user);

        $oauthServer = $this->createMock(OAuth2::class);
        $oauthServer->method('getBearerToken')->willReturn('token');
        $oauthServer->method('verifyAccessToken')->with('token')->willReturn($accessToken);

        $passport = (new OAuthAuthenticator($oauthServer))->authenticate(new Request());

        $this->assertSame($user, $passport->getUser());
    }

    public function testKeepsOAuthErrorResponse(): void
    {
        $oauthError = new OAuth2AuthenticateException('401', 'bearer', 'Service', 'invalid_grant', 'The access token provided has expired.');

        $oauthServer = $this->createMock(OAuth2::class);
        $oauthServer->method('getBearerToken')->willReturn('token');
        $oauthServer->method('verifyAccessToken')->willThrowException($oauthError);
        $authenticator = new OAuthAuthenticator($oauthServer);

        try {
            $authenticator->authenticate(new Request());
            $this->fail('An expired token was accepted.');
        } catch (AuthenticationException $exception) {
            $response = $authenticator->onAuthenticationFailure(new Request(), $exception);
        }

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('{"error":"invalid_grant","error_description":"The access token provided has expired."}', $response->getContent());
        $this->assertStringContainsString('error="invalid_grant"', $response->headers->get('WWW-Authenticate'));
    }
}
