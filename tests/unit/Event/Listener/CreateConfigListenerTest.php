<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Event\Listener;

use Doctrine\ORM\EntityManager;
use FOS\UserBundle\Event\FilterUserResponseEvent;
use FOS\UserBundle\FOSUserEvents;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Wallabag\Entity\Config;
use Wallabag\Entity\User;
use Wallabag\Event\Listener\CreateConfigListener;

final class CreateConfigListenerTest extends TestCase
{
    private $em;

    private ?EventDispatcher $dispatcher = null;

    private $request;

    private ?Response $response = null;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManager::class);
        $requestStack = $this->createMock(RequestStack::class);

        $listener = new CreateConfigListener(
            $this->em,
            20,
            50,
            'fr',
            1,
            1,
            1,
            1,
            $requestStack,
        );

        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber($listener);

        $this->request = Request::create('/');
        $this->response = new Response();
    }

    public function testWithValidUser(): void
    {
        $user = new User();
        $user->setEnabled(true);

        $event = new FilterUserResponseEvent(
            $user,
            $this->request,
            $this->response,
        );

        $config = new Config($user);
        $config->setItemsPerPage(20);
        $config->setFeedLimit(50);
        $config->setLanguage('fr');
        $config->setReadingSpeed(200);

        $this->em->expects($this->once())
            ->method('persist')
            ->willReturn($config);
        $this->em->expects($this->once())
            ->method('flush');

        $this->dispatcher->dispatch(
            $event,
            FOSUserEvents::REGISTRATION_COMPLETED,
        );
    }
}
