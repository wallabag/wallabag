<?php

declare(strict_types=1);

namespace Wallabag\Tests\Functional\Controller\Api;

use FOS\UserBundle\Model\UserManagerInterface;
use Wallabag\Entity\Api\AccessToken;
use Wallabag\Entity\Api\AuthCode;
use Wallabag\Entity\Api\Client;
use Wallabag\Entity\Api\RefreshToken;
use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

final class OAuthAuthenticationTest extends WallabagTestCase
{
    private const TOKEN_PATH = '/oauth/v2/token';
    private const CLIENT_ORIGIN = 'https://oauth-client.example.test';

    public function testPasswordGrantAcceptsFormCredentials(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $this->getTestClient()->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient), [], [
            'HTTP_ORIGIN' => self::CLIENT_ORIGIN,
        ]);

        $this->assertPasswordGrantAuthenticatesUser();
    }

    public function testPasswordGrantAcceptsServerDecodedBasicCredentials(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $parameters = $this->passwordParameters($apiClient);
        unset($parameters['client_id'], $parameters['client_secret']);

        $this->getTestClient()->request('POST', self::TOKEN_PATH, $parameters, [], [
            'HTTP_ORIGIN' => self::CLIENT_ORIGIN,
            'PHP_AUTH_USER' => $apiClient->getPublicId(),
            'PHP_AUTH_PW' => $apiClient->getSecret(),
        ]);

        $this->assertPasswordGrantAuthenticatesUser();
    }

    public function testPasswordGrantAcceptsJsonCredentials(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $this->getTestClient()->request('POST', self::TOKEN_PATH, [], [], [
            'HTTP_ORIGIN' => self::CLIENT_ORIGIN,
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($this->passwordParameters($apiClient), \JSON_THROW_ON_ERROR));

        $this->assertPasswordGrantAuthenticatesUser();
    }

    public function testPasswordGrantAcceptsLegacyQueryCredentials(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $this->getTestClient()->request('GET', self::TOKEN_PATH, $this->passwordParameters($apiClient), [], [
            'HTTP_ORIGIN' => self::CLIENT_ORIGIN,
        ]);

        $this->assertPasswordGrantAuthenticatesUser();
    }

    /**
     * @dataProvider rejectedPasswordGrantRequests
     *
     * @param array<string, string> $overrides
     * @param list<string>          $allowedGrants
     */
    public function testPasswordGrantRejectsInvalidRequests(array $overrides, array $allowedGrants, string $error): void
    {
        $apiClient = $this->createApiClient($allowedGrants);
        $this->getTestClient()->request('POST', self::TOKEN_PATH, array_replace($this->passwordParameters($apiClient), $overrides));

        $this->assertTokenError($error);
    }

    public static function rejectedPasswordGrantRequests(): iterable
    {
        yield 'unknown client' => [[
            'client_id' => '0_unknown_test_client',
        ], ['password'], 'invalid_client'];
        yield 'invalid client secret' => [[
            'client_secret' => 'wrong-secret',
        ], ['password'], 'invalid_client'];
        yield 'invalid password' => [[
            'password' => 'wrong-password',
        ], ['password'], 'invalid_grant'];
        yield 'unknown account' => [[
            'username' => 'unknown-fixture-user',
        ], ['password'], 'invalid_grant'];
        yield 'password grant forbidden for client' => [[], ['refresh_token'], 'unauthorized_client'];
    }

    public function testPasswordGrantAcceptsEmailForUserWithWebTwoFactor(): void
    {
        $apiClient = $this->createApiClient(['password']);
        $em = $this->getEntityManager();
        $apiClient->getUser()->setEmailTwoFactor(true);
        $em->flush();

        $this->getTestClient()->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient, 'bobby@wallabag.org'));
        $tokens = $this->issuedTokens();
        $this->requestUserProfile($tokens['access_token']);

        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->responseJson()['username']);
    }

    public function testRefreshGrantRotatesRefreshTokenAndKeepsUserIdentity(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $client = $this->getTestClient();
        $client->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient, 'admin'));
        $firstTokens = $this->issuedTokens();

        $parameters = $this->refreshParameters($apiClient, $firstTokens['refresh_token']);
        $client->request('POST', self::TOKEN_PATH, $parameters);
        $newTokens = $this->issuedTokens();
        $this->assertNotSame($firstTokens['access_token'], $newTokens['access_token']);
        $this->assertNotSame($firstTokens['refresh_token'], $newTokens['refresh_token']);

        $this->requestUserProfile($newTokens['access_token']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->responseJson()['username']);

        $client->request('POST', self::TOKEN_PATH, $parameters);
        $this->assertTokenError('invalid_grant');

        $client->request('POST', self::TOKEN_PATH, $this->refreshParameters($apiClient, $newTokens['refresh_token']));
        $this->issuedTokens();
    }

    public function testRefreshGrantRejectsTokenFromAnotherClient(): void
    {
        $issuer = $this->createApiClient(['password', 'refresh_token']);
        $otherClient = $this->createApiClient(['refresh_token']);
        $client = $this->getTestClient();
        $client->request('POST', self::TOKEN_PATH, $this->passwordParameters($issuer));
        $tokens = $this->issuedTokens();

        $client->request('POST', self::TOKEN_PATH, $this->refreshParameters($otherClient, $tokens['refresh_token']));
        $this->assertTokenError('invalid_grant');

        $client->request('POST', self::TOKEN_PATH, $this->refreshParameters($issuer, $tokens['refresh_token']));
        $this->issuedTokens();
    }

    public function testExpiredAccessTokenDoesNotAuthenticate(): void
    {
        $apiClient = $this->createApiClient(['password']);
        $this->getTestClient()->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient));
        $tokens = $this->issuedTokens();

        $em = $this->getEntityManager();
        $token = $em->getRepository(AccessToken::class)->findOneBy([
            'token' => $tokens['access_token'],
        ]);
        $this->assertInstanceOf(AccessToken::class, $token);
        $token->setExpiresAt(time() - 60);
        $em->flush();

        $this->requestUserProfile($tokens['access_token']);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testRefreshGrantRejectsExpiredToken(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $client = $this->getTestClient();
        $client->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient));
        $tokens = $this->issuedTokens();

        $em = $this->getEntityManager();
        $token = $em->getRepository(RefreshToken::class)->findOneBy([
            'token' => $tokens['refresh_token'],
        ]);
        $this->assertInstanceOf(RefreshToken::class, $token);
        $token->setExpiresAt(time() - 60);
        $em->flush();

        $client->request('POST', self::TOKEN_PATH, $this->refreshParameters($apiClient, $tokens['refresh_token']));
        $this->assertTokenError('invalid_grant');
    }

    public function testUnknownBearerTokenDoesNotAuthenticate(): void
    {
        $this->requestUserProfile('unknown-test-token');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testOAuthKeepsAccountIdentityAfterUsernameAndEmailChange(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token']);
        $client = $this->getTestClient();
        $client->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient));
        $tokens = $this->issuedTokens();

        $users = $this->getEntityManager()->getRepository(User::class);
        $userManager = self::getContainer()->get(UserManagerInterface::class);
        $user = $users->findOneByUsername('bob');
        $userId = $user->getId();
        $user->setUsername('renamed-bob');
        $user->setEmail('renamed-bob@example.test');
        $userManager->updateUser($user);

        $otherUser = $users->findOneByUsername('empty');
        $otherUser->setUsername('bob');
        $userManager->updateUser($otherUser);

        $this->requestUserProfile($tokens['access_token']);
        $this->assertResponseIsSuccessful();
        $profile = $this->responseJson();
        $this->assertSame($userId, $profile['id']);
        $this->assertSame('renamed-bob', $profile['username']);
        $this->assertSame('renamed-bob@example.test', $profile['email']);

        $client->request('POST', self::TOKEN_PATH, $this->refreshParameters($apiClient, $tokens['refresh_token']));
        $renewedTokens = $this->issuedTokens();
        $this->requestUserProfile($renewedTokens['access_token']);
        $this->assertResponseIsSuccessful();
        $this->assertSame($userId, $this->responseJson()['id']);
    }

    public function testTokenEndpointAllowsCorsPreflight(): void
    {
        $this->getTestClient()->request('OPTIONS', self::TOKEN_PATH, [], [], [
            'HTTP_ORIGIN' => self::CLIENT_ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Access-Control-Allow-Origin', self::CLIENT_ORIGIN);
        $methods = $this->getTestClient()->getResponse()->headers->get('Access-Control-Allow-Methods');
        $this->assertContains('POST', preg_split('/,\s*/', (string) $methods));
    }

    public function testDeletingTokenOwnerEndsAccessWithoutDeletingTheClient(): void
    {
        $apiClient = $this->createApiClient(['password', 'refresh_token'], 'admin');
        $browser = $this->getTestClient();
        $browser->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient));
        $tokens = $this->issuedTokens();
        $this->requestUserProfile($tokens['access_token']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->responseJson()['username']);

        $browser->request('POST', self::TOKEN_PATH, $this->passwordParameters($apiClient, 'admin'));
        $retainedTokens = $this->issuedTokens();

        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername('bob');
        $client = $em->getRepository(Client::class)->find($apiClient->getId());
        $this->assertNotNull($client);

        $authCode = new AuthCode();
        $authCode->setClient($client);
        $authCode->setUser($user);
        $authCode->setToken('account-deletion-fixture-auth-code');
        $authCode->setRedirectUri(self::CLIENT_ORIGIN . '/callback');
        $authCode->setExpiresAt(time() + 3600);

        $retainedAuthCode = clone $authCode;
        $retainedAuthCode->setUser($client->getUser());
        $retainedAuthCode->setToken('account-deletion-fixture-retained-auth-code');

        $em->persist($authCode);
        $em->persist($retainedAuthCode);
        $em->flush();
        $authCodeId = $authCode->getId();
        $retainedAuthCodeId = $retainedAuthCode->getId();
        $this->assertNotNull($authCodeId);
        $this->assertNotNull($retainedAuthCodeId);

        $em->remove($user);
        $em->flush();
        $em->clear();

        $this->assertNull($em->getRepository(AccessToken::class)->findOneBy([
            'token' => $tokens['access_token'],
        ]));
        $this->assertNull($em->getRepository(RefreshToken::class)->findOneBy([
            'token' => $tokens['refresh_token'],
        ]));
        $this->assertNull($em->getRepository(AuthCode::class)->find($authCodeId));
        $this->assertNotNull($em->getRepository(AuthCode::class)->find($retainedAuthCodeId));

        $this->requestUserProfile($tokens['access_token']);
        $this->assertResponseStatusCodeSame(401);
        $browser->request('POST', self::TOKEN_PATH, $this->refreshParameters($apiClient, $tokens['refresh_token']));
        $this->assertTokenError('invalid_grant');
        $this->assertNotNull($this->getEntityManager()->getRepository(Client::class)->find($apiClient->getId()));

        $this->requestUserProfile($retainedTokens['access_token']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->responseJson()['username']);
        $browser->request('POST', self::TOKEN_PATH, $this->refreshParameters($apiClient, $retainedTokens['refresh_token']));
        $this->issuedTokens();
    }

    /**
     * @param list<string> $grants
     */
    private function createApiClient(array $grants, string $owner = 'bob'): Client
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername($owner);
        $apiClient = new Client($user);
        $apiClient->setName('OAuth test client');
        $apiClient->setAllowedGrantTypes($grants);
        $em->persist($apiClient);
        $em->flush();

        return $apiClient;
    }

    /**
     * @return array<string, string>
     */
    private function passwordParameters(Client $apiClient, string $login = 'bob'): array
    {
        return [
            'grant_type' => 'password',
            'client_id' => $apiClient->getPublicId(),
            'client_secret' => $apiClient->getSecret(),
            'username' => $login,
            'password' => 'mypassword',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function refreshParameters(Client $apiClient, string $refreshToken): array
    {
        return [
            'grant_type' => 'refresh_token',
            'client_id' => $apiClient->getPublicId(),
            'client_secret' => $apiClient->getSecret(),
            'refresh_token' => $refreshToken,
        ];
    }

    private function assertPasswordGrantAuthenticatesUser(): void
    {
        $tokens = $this->issuedTokens();
        $headers = $this->getTestClient()->getResponse()->headers;
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->assertResponseHeaderSame('Pragma', 'no-cache');
        $this->assertResponseHeaderSame('Access-Control-Allow-Origin', self::CLIENT_ORIGIN);
        $this->assertSame('bearer', $tokens['token_type']);
        $this->assertSame((int) $_SERVER['WALLABAG_OAUTH_ACCESS_TOKEN_LIFETIME'], $tokens['expires_in']);

        $this->requestUserProfile($tokens['access_token']);
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Access-Control-Allow-Origin', self::CLIENT_ORIGIN);
        $this->assertSame('bob', $this->responseJson()['username']);
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int}
     */
    private function issuedTokens(): array
    {
        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseFormatSame('json');
        $tokens = $this->responseJson();
        $this->assertIsString($tokens['access_token']);
        $this->assertIsString($tokens['refresh_token']);
        $this->assertIsString($tokens['token_type']);
        $this->assertIsInt($tokens['expires_in']);

        return $tokens;
    }

    private function assertTokenError(string $error): void
    {
        $this->assertResponseStatusCodeSame(400);
        $data = $this->responseJson();
        $this->assertSame($error, $data['error']);
        $this->assertArrayNotHasKey('access_token', $data);
    }

    private function requestUserProfile(string $token): void
    {
        $this->getTestClient()->request('GET', '/api/user.json', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_ORIGIN' => self::CLIENT_ORIGIN,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $data = json_decode((string) $this->getTestClient()->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);

        return $data;
    }
}
