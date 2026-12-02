<?php

namespace Wallabag\Tests\Functional\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

class SecurityControllerTest extends WallabagTestCase
{
    public function testCookieNamesAreConfigurable(): void
    {
        $client = $this->getTestClient();
        $container = $client->getContainer();

        $this->assertSame('PHPSESSID', $container->getParameter('session.storage.options')['name']);
        $this->assertSame('wllbg_trusted_computer', $container->getParameter('scheb_two_factor.trusted_device.cookie_name'));
    }

    public function testLoginWithEmail(): void
    {
        $this->logInAsUsingHttp('bigboss@wallabag.org');
        $client = $this->getTestClient();
        $client->followRedirects();

        $crawler = $client->request('GET', '/config');
        $this->assertStringContainsString('config.form_feed.description', $crawler->filter('body')->extract(['_text'])[0]);
    }

    public function testLoginWithout2Factor(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $client->followRedirects();

        $crawler = $client->request('GET', '/config');
        $this->assertStringContainsString('config.form_feed.description', $crawler->filter('body')->extract(['_text'])[0]);
    }

    public function testLogoutRouteAcceptsOnlyPost(): void
    {
        $route = $this->getTestClient()->getContainer()->get('router')->getRouteCollection()->get('fos_user_security_logout');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->getMethods());
    }

    /**
     * @dataProvider provideRejectedLogoutRequests
     */
    public function testRejectedLogoutKeepsSessionAuthenticated(string $method, array $parameters, int $expectedStatus): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();

        $client->request($method, '/logout', $parameters);
        $this->assertResponseStatusCodeSame($expectedStatus);

        $client->request('GET', '/config');
        $this->assertResponseIsSuccessful();
    }

    public static function provideRejectedLogoutRequests(): iterable
    {
        yield 'GET' => ['GET', [], Response::HTTP_METHOD_NOT_ALLOWED];

        // Wallabag renders access-denied errors as not found.
        yield 'POST without token' => ['POST', [], Response::HTTP_NOT_FOUND];
        yield 'POST with invalid token' => ['POST', ['token' => 'invalid-token'], Response::HTTP_NOT_FOUND];
    }

    public function testReaderLogsOutWithCsrfToken(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $entry = $this->getEntityManager()->getRepository(Entry::class)->findOneByUsernameAndNotArchived('admin');
        $crawler = $client->request('GET', '/view/' . $entry->getId());
        $button = $crawler->filter('button[data-shortcuts-target="logout"]');

        $this->assertCount(1, $button);
        $form = $button->form();
        $this->assertSame('POST', $form->getMethod());
        $this->assertNotEmpty($form->getPhpValues()['token']);

        $client->submit($form);
        $this->assertResponseRedirects();
        $this->assertSame('/', parse_url($client->getResponse()->headers->get('Location') ?? '', \PHP_URL_PATH));

        $client->request('GET', '/config');
        $this->assertResponseRedirects();
        $this->assertSame('/login', parse_url($client->getResponse()->headers->get('Location') ?? '', \PHP_URL_PATH));
    }

    public function testAccountMenuLogsOutWithCsrfToken(): void
    {
        $this->logInAs('admin');
        $client = $this->getTestClient();
        $crawler = $client->request('GET', '/config');
        $button = $crawler->filter('button[data-shortcuts-target="logout"]');

        $this->assertCount(1, $button);
        $form = $button->form();
        $this->assertSame('POST', $form->getMethod());
        $this->assertNotEmpty($form->getPhpValues()['token']);

        $client->submit($form);
        $this->assertResponseRedirects();
        $this->assertSame('/', parse_url($client->getResponse()->headers->get('Location') ?? '', \PHP_URL_PATH));

        $client->request('GET', '/config');
        $this->assertResponseRedirects();
        $this->assertSame('/login', parse_url($client->getResponse()->headers->get('Location') ?? '', \PHP_URL_PATH));
    }

    public function testLoginWith2FactorEmail(): void
    {
        $client = $this->getTestClient();

        $client->followRedirects();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em
            ->getRepository(User::class)
            ->findOneByUsername('admin');
        $user->setEmailTwoFactor(true);
        $em->persist($user);
        $em->flush();

        $this->logInAsUsingHttp('admin');
        $crawler = $client->request('GET', '/config');
        $this->assertStringContainsString('trusted', $crawler->filter('body')->extract(['_text'])[0]);

        // restore user
        $user = $em
            ->getRepository(User::class)
            ->findOneByUsername('admin');
        $user->setEmailTwoFactor(false);
        $em->persist($user);
        $em->flush();
    }

    public function testLoginWith2FactorGoogle(): void
    {
        $client = $this->getTestClient();

        $client->followRedirects();

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em
            ->getRepository(User::class)
            ->findOneByUsername('admin');
        $user->setGoogleAuthenticatorSecret('26LDIHYGHNELOQEM');
        $user->setGoogleAuthenticator(true);
        $em->persist($user);
        $em->flush();

        $this->logInAsUsingHttp('admin');
        $crawler = $client->request('GET', '/config');
        $this->assertStringContainsString('trusted', $crawler->filter('body')->extract(['_text'])[0]);

        // restore user
        $user = $em
            ->getRepository(User::class)
            ->findOneByUsername('admin');
        $user->setGoogleAuthenticatorSecret(null);
        $user->setGoogleAuthenticator(false);
        $em->persist($user);
        $em->flush();
    }

    public function testCancelTwoFactorAuthenticationLogsOutWithCsrfToken(): void
    {
        $client = $this->getTestClient();
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername('admin');
        $user->setGoogleAuthenticatorSecret('26LDIHYGHNELOQEM');
        $user->setGoogleAuthenticator(true);
        $em->flush();

        $this->logInAsUsingHttp('admin');
        $crawler = $client->request('GET', '/2fa');
        $this->assertSelectorExists('button[form="two-factor-logout"][data-shortcuts-target="logout"]');
        $form = $crawler->filter('form#two-factor-logout')->form();
        $this->assertSame('POST', $form->getMethod());
        $this->assertNotEmpty($form->getPhpValues()['token']);

        $client->submit($form);
        $this->assertResponseRedirects();
        $this->assertSame('/', parse_url($client->getResponse()->headers->get('Location') ?? '', \PHP_URL_PATH));

        $client->request('GET', '/config');
        $this->assertResponseRedirects();
        $this->assertSame('/login', parse_url($client->getResponse()->headers->get('Location') ?? '', \PHP_URL_PATH));
    }

    public function testEnabledRegistration(): void
    {
        $client = $this->getTestClient();
        $registrationEnabled = filter_var($_ENV['WALLABAG_REGISTRATION_ENABLED'] ?? '0', \FILTER_VALIDATE_BOOL);

        if (!$registrationEnabled) {
            $this->markTestSkipped('fosuser_registration is not enabled.');
        }

        $client->followRedirects();
        $client->request('GET', '/register');
        $this->assertStringContainsString('registration.submit', $client->getResponse()->getContent());
    }

    public function testRegistrationDoesNotRenderCaptchaWhenDisabled(): void
    {
        $client = $this->getTestClient();

        $crawler = $client->request('GET', '/register/');

        $this->assertCount(0, $crawler->filter('input[name="fos_user_registration[captcha]"]'));
    }

    public function testRegistrationWithTakenUsernameAndEmailShowsEachErrorOnce(): void
    {
        $client = $this->getTestClient();
        $crawler = $client->request('GET', '/register/');

        $form = $crawler->filter('button[type=submit]')->form([
            'fos_user_registration[email]' => 'bigboss@wallabag.org',
            'fos_user_registration[username]' => 'admin',
            'fos_user_registration[plainPassword][first]' => 'mypassword',
            'fos_user_registration[plainPassword][second]' => 'mypassword',
        ]);

        $client->submit($form);

        $content = $client->getResponse()->getContent();
        $this->assertFalse($client->getResponse()->isRedirect());
        $this->assertSame(1, substr_count($content, 'fos_user.username.already_used'));
        $this->assertSame(1, substr_count($content, 'fos_user.email.already_used'));
        $this->assertStringNotContainsString('This value is already used.', $content);
    }
}
