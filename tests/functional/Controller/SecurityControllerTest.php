<?php

namespace Wallabag\Tests\Functional\Controller;

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Response;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

class SecurityControllerTest extends WallabagTestCase
{
    public function testDefaultCookieNamesRemainCompatible(): void
    {
        $envPath = static::getContainer()->getParameter('kernel.project_dir') . '/.env';
        $defaults = (new Dotenv())->parse((string) file_get_contents($envPath), $envPath);

        $this->assertSame('PHPSESSID', $defaults['WALLABAG_SESSION_COOKIE_NAME']);
        $this->assertSame('wllbg_trusted_computer', $defaults['WALLABAG_TRUSTED_DEVICE_COOKIE_NAME']);
    }

    /**
     * @backupGlobals enabled
     */
    public function testCookieNamesAreConfigurable(): void
    {
        $_SERVER['WALLABAG_SESSION_COOKIE_NAME'] = $_ENV['WALLABAG_SESSION_COOKIE_NAME'] = 'wallabag-test-session';
        $_SERVER['WALLABAG_TRUSTED_DEVICE_COOKIE_NAME'] = $_ENV['WALLABAG_TRUSTED_DEVICE_COOKIE_NAME'] = 'wallabag-test-trusted-device';
        $container = $this->getNewClient()->getContainer();

        $this->assertSame('wallabag-test-session', $container->getParameter('session.storage.options')['name']);
        $this->assertSame('wallabag-test-trusted-device', $container->getParameter('scheb_two_factor.trusted_device.cookie_name'));
    }

    public function testLoginWithEmail(): void
    {
        $this->logInAsUsingHttp('bigboss@wallabag.org');
        $client = $this->getTestClient();
        $client->followRedirects();

        $crawler = $client->request('GET', '/config');
        $this->assertStringContainsString('config.form_feed.description', $crawler->filter('body')->extract(['_text'])[0]);
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
    }

    public function testLoginWithout2Factor(): void
    {
        $this->logInAsUsingHttp('admin');
        $client = $this->getTestClient();

        $client->request('GET', '/config');
        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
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
        $target = $crawler->filter('form#logout-form[data-shortcuts-target="logout"]');

        $this->assertCount(1, $target);
        $form = $target->form();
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
        $button = $crawler->filter('button[type="submit"][form="logout-form"]');

        $this->assertCount(1, $button);
        $this->assertSelectorExists('form#logout-form[data-shortcuts-target="logout"]');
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

    public function testLoginAcceptsExistingSaltedPasswordHash(): void
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername('bob');
        $user->setSalt('wallabag-test-salt');
        // SHA-512 digest for the fixture password with the legacy hasher settings.
        $user->setPassword('dxqgFKgk4TGEGodvuS/gGYadfIvpl0clfniHbySfruy0DrwFNy+7TLHERuQldxYgdiCAby+BgNPvggUB2aGdzQ==');
        $em->flush();

        $this->logInAsUsingHttp('bob');
        $this->getTestClient()->request('GET', '/config');

        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
    }

    /**
     * @dataProvider invalidCredentials
     */
    public function testLoginRejectsInvalidCredentials(string $username, string $password): void
    {
        $this->logInAsUsingHttp($username, $password);
        $this->assertResponseRedirects('http://localhost/login');

        $this->getTestClient()->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/login');
    }

    public static function invalidCredentials(): iterable
    {
        yield 'wrong password' => ['bob', 'wrong-password'];
        yield 'unknown user' => ['unknown-fixture-user', 'mypassword'];
    }

    public function testLoginRejectsInvalidCsrfToken(): void
    {
        $client = $this->getTestClient();
        $form = $client->request('GET', '/login')->filter('form[name=loginform]')->form();
        $client->submit($form, [
            '_username' => 'bob',
            '_password' => 'mypassword',
            '_csrf_token' => 'invalid-test-token',
        ]);
        $this->assertResponseRedirects('http://localhost/login');

        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testLoginRestoresTargetPathAndLogoutEndsSession(): void
    {
        $client = $this->getTestClient();
        $client->request('GET', '/developer');
        $this->assertResponseRedirects('http://localhost/login');

        $this->logInAsUsingHttp('bob');
        $this->assertResponseRedirects('http://localhost/developer');
        $crawler = $client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSame('fr', $client->getRequest()->getLocale());

        $client->submit($crawler->filter('form#logout-form')->form());
        $this->assertResponseRedirects();
        $client->request('GET', '/developer');
        $this->assertResponseRedirects('http://localhost/login');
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
        $this->assertSelectorExists('button[type="submit"][form="logout-form"]');
        $form = $crawler->filter('form#logout-form[data-shortcuts-target="logout"]')->form();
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
