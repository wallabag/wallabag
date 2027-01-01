<?php

namespace Wallabag\Tests\Functional\Controller;

use FOS\UserBundle\Model\UserManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Http\Event\InteractiveLoginEvent;
use Symfony\Component\Security\Http\SecurityEvents;
use Wallabag\Entity\User;
use Wallabag\Event\Subscriber\RemoteUserSubscriber;
use Wallabag\Tests\Functional\WallabagTestCase;

final class RemoteUserAuthenticationTest extends WallabagTestCase
{
    private const TRUSTED_PROXY = '127.0.0.1';

    public function testSignsInByUsername(): void
    {
        $this->requestAs('/config', 'admin');

        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
    }

    public function testDoesNotSignInByEmail(): void
    {
        $this->requestAs('/config', 'bobby@wallabag.org');

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testUsernameMatchingAnotherAccountsEmailSignsInTheUsernameOwner(): void
    {
        $em = $this->getEntityManager();
        $em->getRepository(User::class)->findOneByUsername('admin')->setUsername('bobby@wallabag.org');
        $em->flush();

        $this->requestAs('/config', 'bobby@wallabag.org');

        $this->assertResponseIsSuccessful();
        $this->assertSame('bobby@wallabag.org', $this->getLoggedInUser()->getUsername());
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

    public function testSameAccountKeepsSessionWithoutAnotherLogin(): void
    {
        $client = $this->getTestClient();
        // Keep the same event dispatcher, and so the listener, for both requests.
        $client->disableReboot();
        $logins = new \ArrayObject();
        $client->getContainer()->get('event_dispatcher')->addListener(SecurityEvents::INTERACTIVE_LOGIN, static function (InteractiveLoginEvent $event) use ($logins): void {
            $logins->append($event);
        });

        $this->requestAs('/config', 'bob');
        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
        $this->assertCount(1, $logins);
        $sessionCookie = $client->getCookieJar()->get('MOCKSESSID');
        $this->assertNotNull($sessionCookie);

        $this->requestAs('/config', 'bob');
        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
        $this->assertCount(1, $logins);
        $this->assertSame($sessionCookie->getValue(), $client->getCookieJar()->get('MOCKSESSID')->getValue());
    }

    public function testApiIgnoresTheHeader(): void
    {
        $this->requestAs('/api/entries', 'admin');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testApiAndOauthRequestsLeaveTheUserManagerUntouched(): void
    {
        $userManager = $this->createMock(UserManagerInterface::class);
        $userManager->expects(self::never())->method('findUserByUsername');
        $userManager->expects(self::never())->method('findUserByEmail');
        $userManager->expects(self::never())->method('findUserByUsernameOrEmail');
        $client = $this->getTestClient();
        $client->disableReboot();
        $client->getContainer()->set(RemoteUserSubscriber::class, new RemoteUserSubscriber(
            'X-Remote-User',
            [self::TRUSTED_PROXY],
            $userManager,
            $client->getContainer()->get('security.firewall.map'),
            new NullLogger(),
        ));

        $this->requestAs('/api/entries', 'admin');
        $this->assertResponseStatusCodeSame(401);

        $this->requestAs('/oauth/v2/token', 'admin');
        $this->assertFalse($client->getResponse()->isSuccessful());
    }

    private function requestAs(string $uri, string $user, string $remoteAddress = self::TRUSTED_PROXY): void
    {
        $this->getTestClient()->request('GET', $uri, [], [], [
            'REMOTE_ADDR' => $remoteAddress,
            'HTTP_X_REMOTE_USER' => $user,
        ]);
    }
}
