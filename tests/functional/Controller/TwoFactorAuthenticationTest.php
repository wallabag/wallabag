<?php

namespace Wallabag\Tests\Functional\Controller;

use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Form;
use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

final class TwoFactorAuthenticationTest extends WallabagTestCase
{
    private const TOTP_SECRET = '26LDIHYGHNELOQEM';
    private const RECOVERY_CODE = 'test-recovery-code';

    public function testEmailChallengeKeepsSessionPartialUntilCodeIsVerified(): void
    {
        $client = $this->getTestClient();
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername('admin');
        $user->setEmailTwoFactor(true);
        $user->setBackupCodes(null);
        $em->flush();

        $rememberMeCookieName = $_SERVER['WALLABAG_REMEMBER_ME_COOKIE_NAME'];
        $this->logInAsUsingHttp('admin');
        $this->assertBrowserNotHasCookie($rememberMeCookieName);
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');
        $client->request('GET', '/settings');
        $this->assertResponseRedirects('http://localhost/2fa');

        $form = $this->getChallengeForm($client);
        $this->assertTrue($form->has('_trusted'));
        $this->assertBrowserNotHasCookie($rememberMeCookieName);
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);

        $user = $this->getEntityManager()->getRepository(User::class)->findOneByUsername('admin');
        $code = $user->getEmailAuthCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/D', $code);
        $this->assertEmailAddressContains($email, 'To', 'bigboss@wallabag.org');
        $this->assertEmailTextBodyContains($email, $code);

        $client->submit($form, [
            '_auth_code' => 'invalid-code',
        ]);
        $this->assertResponseRedirects('http://localhost/2fa');
        $this->assertBrowserNotHasCookie($rememberMeCookieName);
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');

        $client->submit($this->getChallengeForm($client), [
            '_auth_code' => $code,
        ]);
        $this->assertResponseRedirects();
        $this->assertResponseHasCookie($rememberMeCookieName);
        $rememberMeCookie = $client->getCookieJar()->get($rememberMeCookieName);
        $this->assertNotNull($rememberMeCookie);
        $client->request('GET', '/settings');
        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());

        $client = $this->getNewClient();
        $client->getCookieJar()->set($rememberMeCookie);
        $client->request('GET', '/settings');
        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
    }

    public function testLogoutCancelsPendingTwoFactorChallenge(): void
    {
        $this->enableTotpFor('bob');
        $client = $this->getTestClient();
        $this->logInAsUsingHttp('bob');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');

        $crawler = $client->followRedirect();
        $cancel = $crawler->filter('button[type="submit"][form="logout-form"]');
        $client->submit($cancel->form());
        $this->assertResponseRedirects();
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testTotpChallengeRejectsExpiredCodeAndAcceptsCurrentCode(): void
    {
        $this->enableTotpFor('bob');
        $client = $this->getTestClient();

        ClockMock::withClockMock(1700000010);

        try {
            // Six-digit SHA-1 vectors for the fixture secret with a 30-second period.
            $this->logInAsUsingHttp('bob');
            $client->submit($this->getChallengeForm($client), [
                '_auth_code' => '963784',
            ]);
            $this->assertResponseRedirects('http://localhost/2fa');

            $client->submit($this->getChallengeForm($client), [
                '_auth_code' => '327964',
            ]);
            $this->assertResponseRedirects();
            $client->request('GET', '/config');
            $this->assertResponseIsSuccessful();
            $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
        } finally {
            ClockMock::withClockMock(false);
        }
    }

    public function testRecoveryCodeIsConsumedAcrossSessions(): void
    {
        $this->enableTotpFor('bob', self::RECOVERY_CODE);
        $client = $this->getTestClient();
        $this->logInAsUsingHttp('bob');
        $client->submit($this->getChallengeForm($client), [
            '_auth_code' => self::RECOVERY_CODE,
        ]);
        $this->assertResponseRedirects();
        $client->request('GET', '/config');
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->getLoggedInUser()->getBackupCodes());

        $client = $this->getNewClient();
        $this->logInAsUsingHttp('bob');
        $client->submit($this->getChallengeForm($client), [
            '_auth_code' => self::RECOVERY_CODE,
        ]);
        $this->assertResponseRedirects('http://localhost/2fa');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');
    }

    /**
     * @backupGlobals enabled
     */
    public function testTrustedDeviceIsScopedToTheAccount(): void
    {
        $_SERVER['APP_SECRET'] = $_ENV['APP_SECRET'] = 'wallabag-test-only-signing-key-for-cookies';
        $client = $this->getNewClient();
        $this->enableTotpFor('bob', self::RECOVERY_CODE);
        $this->enableTotpFor('empty');
        $this->logInAsUsingHttp('bob');
        $client->submit($this->getChallengeForm($client), [
            '_auth_code' => self::RECOVERY_CODE,
            '_trusted' => true,
        ]);
        $this->assertResponseRedirects();
        $cookie = $client->getCookieJar()->get($_SERVER['WALLABAG_TRUSTED_DEVICE_COOKIE_NAME']);
        $this->assertNotNull($cookie);

        $client = $this->getNewClient();
        $this->logInAsUsingHttp('bob');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');

        $client = $this->getNewClient();
        $client->getCookieJar()->set($cookie);
        $this->logInAsUsingHttp('bob');
        $client->request('GET', '/config');
        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());

        $client = $this->getNewClient();
        $client->getCookieJar()->set($cookie);
        $this->logInAsUsingHttp('empty');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');
    }

    private function enableTotpFor(string $username, ?string $recoveryCode = null): void
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername($username);
        $user->setGoogleAuthenticatorSecret(self::TOTP_SECRET);
        $user->setGoogleAuthenticator(true);

        if (null !== $recoveryCode) {
            $user->setBackupCodes([password_hash($recoveryCode, \PASSWORD_DEFAULT)]);
        }
        $em->flush();
    }

    private function getChallengeForm(KernelBrowser $client): Form
    {
        $crawler = $client->request('GET', '/2fa');
        $this->assertResponseIsSuccessful();

        return $crawler->filter('form[action="/2fa_check"]')->form();
    }
}
