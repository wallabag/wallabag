<?php

declare(strict_types=1);

namespace Wallabag\Tests\Functional\Controller;

use Symfony\Component\Mime\Email;
use Wallabag\Entity\User;
use Wallabag\Tests\Fixtures\AccountEmailTestKernel;
use Wallabag\Tests\Functional\WallabagTestCase;

final class AccountEmailAuthenticationTest extends WallabagTestCase
{
    public function testRegistrationConfirmationStartsWebSession(): void
    {
        $client = $this->getTestClient();
        $crawler = $client->request('GET', '/register/');
        $form = $crawler->filter('form.fos_user_registration_register')->form();
        $client->submit($form, [
            'fos_user_registration[username]' => 'confirm-fixture',
            'fos_user_registration[email]' => 'confirm-fixture@example.test',
            'fos_user_registration[plainPassword][first]' => 'fixture-password',
            'fos_user_registration[plainPassword][second]' => 'fixture-password',
        ]);
        $this->assertResponseRedirects('/register/check-email');
        $confirmationUrl = $this->getAccountEmailUrl('confirm-fixture@example.test');

        $user = $this->getEntityManager()->getRepository(User::class)->findOneByUsername('confirm-fixture');
        $this->assertFalse($user->isEnabled());

        $client = $this->getNewClient();
        $client->request('GET', $confirmationUrl);
        $this->assertResponseRedirects('/register/confirmed');
        $client->request('GET', '/config');

        $this->assertResponseIsSuccessful();
        $this->assertSame('confirm-fixture', $this->getLoggedInUser()->getUsername());

        $user = $this->getEntityManager()->getRepository(User::class)->findOneByUsername('confirm-fixture');
        $this->assertTrue($user->isEnabled());
        $this->assertNull($user->getConfirmationToken());
    }

    public function testPasswordResetAllowsLoginWithNewPassword(): void
    {
        $client = $this->getTestClient();
        $crawler = $client->request('GET', '/resetting/request');
        $client->submit($crawler->filter('form.fos_user_resetting_request')->form(), [
            'username' => 'bob',
        ]);
        $this->assertResponseRedirects();
        $resetUrl = $this->getAccountEmailUrl('bobby@wallabag.org');

        $client = $this->getNewClient();
        $crawler = $client->request('GET', $resetUrl);
        $client->submit($crawler->filter('form.fos_user_resetting_reset')->form(), [
            'fos_user_resetting_form[plainPassword][first]' => 'new-fixture-password',
            'fos_user_resetting_form[plainPassword][second]' => 'new-fixture-password',
        ]);
        $this->assertResponseRedirects();

        $client = $this->getNewClient();
        $this->logInAsUsingHttp('bob');
        $this->assertResponseRedirects('http://localhost/login');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/login');

        $client = $this->getNewClient();
        $this->logInAsUsingHttp('bob', 'new-fixture-password');
        $client->request('GET', '/config');
        $this->assertResponseIsSuccessful();
        $this->assertSame('bob', $this->getLoggedInUser()->getUsername());
        $this->assertNull($this->getLoggedInUser()->getConfirmationToken());
    }

    protected static function getKernelClass(): string
    {
        return AccountEmailTestKernel::class;
    }

    private function getAccountEmailUrl(string $recipient): string
    {
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertEmailAddressContains($email, 'To', $recipient);
        $this->assertSame(1, preg_match('~\bhttp://localhost/\S+~', (string) $email->getTextBody(), $matches));

        return $matches[0];
    }
}
