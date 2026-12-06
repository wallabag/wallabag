<?php

namespace Wallabag\Tests\Functional\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Form;
use Wallabag\Entity\User;
use Wallabag\Tests\Functional\WallabagTestCase;

final class TwoFactorAuthenticationTest extends WallabagTestCase
{
    public function testEmailChallengeKeepsSessionPartialUntilCodeIsVerified(): void
    {
        $client = $this->getTestClient();
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneByUsername('admin');
        $user->setEmailTwoFactor(true);
        $user->setBackupCodes(null);
        $em->flush();

        $this->logInAsUsingHttp('admin');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');
        $client->request('GET', '/settings');
        $this->assertResponseRedirects('http://localhost/2fa');

        $form = $this->getChallengeForm($client);
        $this->assertTrue($form->has('_trusted'));
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);

        $user = $this->getEntityManager()->getRepository(User::class)->findOneByUsername('admin');
        $code = $user->getEmailAuthCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/D', $code);
        $this->assertEmailAddressContains($email, 'To', 'bigboss@wallabag.org');
        $this->assertEmailTextBodyContains($email, $code);

        $client->submit($form, ['_auth_code' => 'invalid-code']);
        $this->assertResponseRedirects('http://localhost/2fa');
        $client->request('GET', '/config');
        $this->assertResponseRedirects('http://localhost/2fa');

        $client->submit($this->getChallengeForm($client), ['_auth_code' => $code]);
        $this->assertResponseRedirects();
        $client->request('GET', '/settings');
        $this->assertResponseIsSuccessful();
        $this->assertSame('admin', $this->getLoggedInUser()->getUsername());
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

    private function getChallengeForm(KernelBrowser $client): Form
    {
        $crawler = $client->request('GET', '/2fa');
        $this->assertResponseIsSuccessful();

        return $crawler->filter('form[action="/2fa_check"]')->form();
    }
}
