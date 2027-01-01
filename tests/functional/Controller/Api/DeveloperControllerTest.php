<?php

namespace Wallabag\Tests\Functional\Controller\Api;

use Wallabag\Entity\Api\Client;
use Wallabag\Entity\Api\RefreshToken;
use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

class DeveloperControllerTest extends WallabagTestCase
{
    public function testCreateClient(): void
    {
        $this->logInAsUsingHttp('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/developer/client/create');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('button[id=client_save]')->form();

        $data = [
            'client[name]' => 'My app',
        ];

        $crawler = $client->submit($form, $data);

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $credentials = $crawler->filter('.settings table strong code')->extract(['_text']);
        $this->assertCount(3, $credentials);
        [$name, $clientId, $clientSecret] = $credentials;
        $this->assertSame('My app', $name);

        $this->getEntityManager()->clear();
        $apiClient = $this->getEntityManager()->getRepository(Client::class)->findOneBy([
            'name' => 'My app',
        ]);
        $this->assertNotNull($apiClient);
        $this->assertSame($apiClient->getPublicId(), $clientId);
        $this->assertSame('admin', $apiClient->getUser()->getUsername());
        $this->assertSame([null], $apiClient->getRedirectUris());
        $this->assertSame(['token', 'authorization_code', 'password', 'refresh_token'], $apiClient->getAllowedGrantTypes());

        $client = $this->getNewClient();
        $client->request('POST', '/oauth/v2/token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'grant_type' => 'password',
            'username' => 'admin',
            'password' => 'mypassword',
        ]);
        $this->assertResponseStatusCodeSame(200);
        $tokens = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $client->request('GET', '/api/entries.json', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token'],
        ]);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testCreateClientWithRedirectUri(): void
    {
        $this->logInAsUsingHttp('admin');
        $client = $this->getTestClient();
        $crawler = $client->request('GET', '/developer/client/create');
        $redirectUri = 'https://example.com/callback?from=desktop&workspace=1';
        $client->submit($crawler->filter('button[id=client_save]')->form(), [
            'client[name]' => 'My app',
            'client[redirect_uris]' => $redirectUri,
        ]);

        $this->assertResponseIsSuccessful();
        $this->getEntityManager()->clear();
        $apiClient = $this->getEntityManager()->getRepository(Client::class)->findOneBy(['name' => 'My app']);
        $this->assertNotNull($apiClient);
        $this->assertSame([$redirectUri], $apiClient->getRedirectUris());
    }

    public function testListingClient(): void
    {
        $adminClient = $this->createApiClientForUser('admin');
        $bobClient = $this->createApiClientForUser('bob');
        $this->logInAsUsingHttp('admin');
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/developer');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(1, $crawler->filter('form[name=delete-client]'));
        $this->assertStringContainsString($adminClient->getPublicId(), $crawler->filter('body')->text());
        $this->assertStringNotContainsString($bobClient->getPublicId(), $crawler->filter('body')->text());
    }

    public function testListingClientsShowsEmptyStateForUserWithoutClients(): void
    {
        $this->createApiClientForUser('admin');
        $this->logInAsUsingHttp('bob');

        $crawler = $this->getTestClient()->request('GET', '/developer');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('form[name=delete-client]'));
        $this->assertStringContainsString('developer.existing_clients.no_client', $crawler->filter('body')->text());
    }

    public function testDeveloperHowto(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/developer/howto/first-app');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testClientDeletionRequiresOwnershipAndCsrfToken(): void
    {
        $adminClient = $this->createApiClientForUser('admin');
        $bobClient = $this->createApiClientForUser('bob');
        $client = $this->getTestClient();
        $this->logInAsUsingHttp('bob');
        $crawler = $client->request('GET', '/developer');
        $form = $crawler->filter('form[name=delete-client]')->form();

        $client->request('POST', '/developer/client/delete/' . $bobClient->getId());
        $this->assertResponseStatusCodeSame(400);

        $client->request('POST', '/developer/client/delete/' . $adminClient->getId(), $form->getPhpValues());
        $this->assertResponseStatusCodeSame(404);
        $repository = $this->getEntityManager()->getRepository(Client::class);
        $this->assertNotNull($repository->find($adminClient->getId()));
        $this->assertNotNull($repository->find($bobClient->getId()));
    }

    public function testRemovingOwnClientRevokesItsTokens(): void
    {
        $apiClient = $this->createApiClientForUser('admin');
        $client = $this->getTestClient();
        $clientCredentials = [
            'client_id' => $apiClient->getPublicId(),
            'client_secret' => $apiClient->getSecret(),
        ];
        $client->request('POST', '/oauth/v2/token', $clientCredentials + [
            'grant_type' => 'password',
            'username' => 'admin',
            'password' => 'mypassword',
        ]);
        $this->assertResponseIsSuccessful();
        $tokens = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $refreshTokenCriteria = [
            'token' => $tokens['refresh_token'],
        ];
        $this->assertNotNull($this->getEntityManager()->getRepository(RefreshToken::class)->findOneBy($refreshTokenCriteria));
        $authorization = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token'],
        ];
        $client->request('GET', '/api/user.json', [], [], $authorization);
        $this->assertResponseIsSuccessful();

        $this->logInAsUsingHttp('admin');
        $crawler = $client->request('GET', '/developer');
        $form = $crawler->filter('form[name=delete-client]')->form();
        $client->submit($form);
        $this->assertResponseRedirects('/developer', 302);
        $this->assertNull($this->getEntityManager()->getRepository(Client::class)->find($apiClient->getId()));
        $this->assertNull($this->getEntityManager()->getRepository(RefreshToken::class)->findOneBy($refreshTokenCriteria));

        $client = $this->getNewClient();
        $client->request('GET', '/api/user.json', [], [], $authorization);
        $this->assertResponseStatusCodeSame(401);
        $client->request('POST', '/oauth/v2/token', $clientCredentials + [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    private function createApiClientForUser(string $username): Client
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername($username);
        $apiClient = new Client($user);
        $apiClient->setName('My app');
        $apiClient->setAllowedGrantTypes(['password', 'refresh_token']);
        $em->persist($apiClient);
        $em->flush();

        return $apiClient;
    }
}
