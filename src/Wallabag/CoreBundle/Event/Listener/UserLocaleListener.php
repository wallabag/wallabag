<?php

namespace Wallabag\CoreBundle\Event\Listener;

use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Http\Event\InteractiveLoginEvent;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Wallabag\UserBundle\Entity\User;

/**
 * Stores the locale of the user in the session after the login.
 * If no locale are defined (if user doesn't change it from the login screen), override it with the user's config one.
 *
 * This can be used by the LocaleListener afterwards.
 *
 * @see http://symfony.com/doc/master/cookbook/session/locale_sticky_session.html
 */
class UserLocaleListener
{
    private SessionInterface $session;
    private LocaleAwareInterface $translator;

    public function __construct(SessionInterface $session, LocaleAwareInterface $translator)
    {
        $this->session = $session;
        $this->translator = $translator;
    }

    public function onInteractiveLogin(InteractiveLoginEvent $event)
    {
        $user = $event->getAuthenticationToken()->getUser();
        \assert($user instanceof User);

        $language = $user->getConfig()->getLanguage();

        if (null !== $language && null === $this->session->get('_locale')) {
            $this->session->set('_locale', $language);
            $event->getRequest()->setLocale($language);
            $this->translator->setLocale($language);
        }
    }
}
