<?php

namespace Wallabag\Security;

use FOS\OAuthServerBundle\Security\Authentication\Token\OAuthToken;
use OAuth2\OAuth2;
use OAuth2\OAuth2AuthenticateException;
use OAuth2\OAuth2ServerException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Wallabag\Entity\Api\AccessToken;
use Wallabag\Entity\User;

/**
 * Authenticates API requests by their bearer token and keeps the OAuth2 error responses.
 */
class OAuthAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly OAuth2 $oauthServer,
    ) {
    }

    public function supports(Request $request): bool
    {
        return null !== $this->oauthServer->getBearerToken($request);
    }

    public function authenticate(Request $request): Passport
    {
        $bearerToken = $this->oauthServer->getBearerToken($request);

        try {
            $accessToken = $this->oauthServer->verifyAccessToken($bearerToken);
        } catch (OAuth2ServerException $e) {
            throw new AuthenticationException('OAuth2 authentication failed', 0, $e);
        }

        $user = $accessToken instanceof AccessToken ? $accessToken->getUser() : null;

        if (!$user instanceof User) {
            throw new CustomUserMessageAuthenticationException('The access token does not belong to any user.');
        }

        $passport = new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn (): User => $user));
        $passport->setAttribute('access_token', $bearerToken);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();

        $token = new OAuthToken($user->getRoles());
        $token->setToken($passport->getAttribute('access_token'));
        $token->setUser($user);

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $previous = $exception->getPrevious();

        if ($previous instanceof OAuth2ServerException) {
            return $previous->getHttpResponse();
        }

        return (new OAuth2AuthenticateException(
            (string) Response::HTTP_UNAUTHORIZED,
            OAuth2::TOKEN_TYPE_BEARER,
            $this->oauthServer->getVariable(OAuth2::CONFIG_WWW_REALM),
            'access_denied',
            $exception instanceof AccountStatusException ? $exception->getMessage() : $exception->getMessageKey(),
        ))->getHttpResponse();
    }
}
