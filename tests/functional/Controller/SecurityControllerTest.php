<?php

namespace Wallabag\Tests\Functional\Controller;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Component\Dotenv\Dotenv;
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

    public function testLoginAcceptsExistingSaltedPasswordHash(): void
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername('bob');
        $user->setSalt('wallabag-test-salt');
        // SHA-512 digest for the fixture password with the legacy hasher settings.
        $user->setPassword('dxqgFKgk4TGEGodvuS/gGYadfIvpl0clfniHbySfruy0DrwFNy+7TLHERuQldxYgdiCAby+BgNPvggUB2aGdzQ==');
        $em->flush();

        $hasher = self::getContainer()->get('security.password_hasher');
        $this->assertTrue($hasher->isPasswordValid($user, 'mypassword'));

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
        $client = $this->getTestClient();
        $client->disableReboot();
        $handler = new TestHandler(Logger::ERROR);
        static::getContainer()->get('monolog.logger')->pushHandler($handler);

        $this->logInAsUsingHttp($username, $password);
        $this->assertResponseRedirects('http://localhost/login');
        $this->assertCount(1, array_filter(
            $handler->getRecords(),
            static fn ($record): bool => str_starts_with($record['message'], 'Authentication failure for user "' . $username . '"'),
        ));

        $client->request('GET', '/config');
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
        $client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSame('fr', $client->getRequest()->getLocale());

        $client->request('GET', '/logout');
        $this->assertResponseRedirects();
        $client->request('GET', '/developer');
        $this->assertResponseRedirects('http://localhost/login');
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
