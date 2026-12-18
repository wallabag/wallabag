<?php

namespace Wallabag\Tests\Functional\Controller;

use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

/**
 * .env.test trusts X-Remote-User from 127.0.0.1, the test client's address.
 */
final class RemoteUserAuthenticationTest extends WallabagTestCase
{
    private const TRUSTED_PROXY = '127.0.0.1';

    public function testSignsInByUsername(): void
    {
        $this->requestAs('/config', 'admin');

        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
    }

    public function testSignsInByEmail(): void
    {
        $this->requestAs('/config', 'bobby@wallabag.org');

        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
    }

    public function testUnknownUserGetsTheLoginForm(): void
    {
        $this->requestAs('/config', 'nobody@wallabag.org');

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testDisabledUserGetsTheLoginForm(): void
    {
        $em = $this->getEntityManager();
        $em->getRepository(User::class)->findOneByUsername('bob')->setEnabled(false);
        $em->flush();

        $this->requestAs('/config', 'bob');

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testHeaderFromUntrustedAddressIsIgnored(): void
    {
        $this->requestAs('/config', 'admin', '192.0.2.1');

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testSkipsTheTwoFactorChallenge(): void
    {
        $em = $this->getEntityManager();
        $em->getRepository(User::class)->findOneByUsername('admin')->setEmailTwoFactor(true);
        $em->flush();

        $this->requestAs('/config', 'admin');

        $this->assertResponseIsSuccessful();
        $this->assertEmailCount(0);
    }

    public function testFollowsTheUserTheProxySends(): void
    {
        $this->requestAs('/config', 'admin');
        $this->assertResponseIsSuccessful();

        $this->requestAs('/config', 'bob');

        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
    }

    public function testSignsOutWhenTheProxyStopsSendingTheHeader(): void
    {
        $this->requestAs('/config', 'admin');
        $this->assertResponseIsSuccessful();

        $this->getTestClient()->request('GET', '/config', [], [], ['REMOTE_ADDR' => self::TRUSTED_PROXY]);

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testKeepsPasswordSignInWithoutTheHeader(): void
    {
        $this->logInAsUsingHttp('admin');

        $this->getTestClient()->request('GET', '/config');

        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
    }

    public function testApiIgnoresTheHeader(): void
    {
        $this->requestAs('/api/entries', 'admin');

        $this->assertResponseStatusCodeSame(401);
    }

    private function requestAs(string $uri, string $user, string $remoteAddress = self::TRUSTED_PROXY): void
    {
        $this->getTestClient()->request('GET', $uri, [], [], [
            'REMOTE_ADDR' => $remoteAddress,
            'HTTP_X_REMOTE_USER' => $user,
        ]);
    }
}
