<?php

namespace Tests\Wallabag\CoreBundle\Event\Listener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Event\InteractiveLoginEvent;
use Symfony\Component\Translation\IdentityTranslator;
use Wallabag\CoreBundle\Entity\Config;
use Wallabag\CoreBundle\Event\Listener\UserLocaleListener;
use Wallabag\UserBundle\Entity\User;

class UserLocaleListenerTest extends TestCase
{
    public function testWithLanguage()
    {
        $session = new Session(new MockArraySessionStorage());
        $translator = new IdentityTranslator();
        $translator->setLocale('en');
        $listener = new UserLocaleListener($session, $translator);

        $user = new User();
        $user->setEnabled(true);

        $config = new Config($user);
        $config->setLanguage('fr');

        $user->setConfig($config);

        $userToken = new UsernamePasswordToken($user, '', 'test');
        $request = Request::create('/');
        $event = new InteractiveLoginEvent($request, $userToken);

        $listener->onInteractiveLogin($event);

        $this->assertSame('fr', $session->get('_locale'));
        $this->assertSame('fr', $request->getLocale());
        $this->assertSame('fr', $translator->getLocale());
    }

    public function testWithoutLanguage()
    {
        $session = new Session(new MockArraySessionStorage());
        $translator = new IdentityTranslator();
        $translator->setLocale('en');
        $listener = new UserLocaleListener($session, $translator);

        $user = new User();
        $user->setEnabled(true);

        $config = new Config($user);

        $user->setConfig($config);

        $userToken = new UsernamePasswordToken($user, '', 'test');
        $request = Request::create('/');
        $event = new InteractiveLoginEvent($request, $userToken);

        $listener->onInteractiveLogin($event);

        $this->assertNull($session->get('_locale'));
        $this->assertSame('en', $request->getLocale());
        $this->assertSame('en', $translator->getLocale());
    }

    public function testWithLanguageFromSession()
    {
        $session = new Session(new MockArraySessionStorage());
        $translator = new IdentityTranslator();
        $translator->setLocale('en');
        $listener = new UserLocaleListener($session, $translator);
        $session->set('_locale', 'de');

        $user = new User();
        $user->setEnabled(true);

        $config = new Config($user);
        $config->setLanguage('fr');

        $user->setConfig($config);

        $userToken = new UsernamePasswordToken($user, '', 'test');
        $request = Request::create('/');
        $event = new InteractiveLoginEvent($request, $userToken);

        $listener->onInteractiveLogin($event);

        $this->assertSame('de', $session->get('_locale'));
        $this->assertSame('en', $request->getLocale());
        $this->assertSame('en', $translator->getLocale());
    }
}
