<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\ParamConverter;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\ParamConverter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Wallabag\Entity\User;
use Wallabag\ParamConverter\UsernameFeedTokenConverter;
use Wallabag\Repository\UserRepository;

final class UsernameFeedTokenConverterTest extends TestCase
{
    public function testSupportsWithNoRegistry(): void
    {
        $params = new ParamConverter([]);
        $converter = new UsernameFeedTokenConverter();

        $this->assertFalse($converter->supports($params));
    }

    public function testSupportsWithNoRegistryManagers(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);

        $registry->expects($this->once())
            ->method('getManagers')
            ->willReturn([]);

        $params = new ParamConverter([]);
        $converter = new UsernameFeedTokenConverter($registry);

        $this->assertFalse($converter->supports($params));
    }

    public function testSupportsWithNoConfigurationClass(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);

        $registry->expects($this->once())
            ->method('getManagers')
            ->willReturn([
                'default' => null,
            ]);

        $params = new ParamConverter([]);
        $converter = new UsernameFeedTokenConverter($registry);

        $this->assertFalse($converter->supports($params));
    }

    public function testSupportsWithNotTheGoodClass(): void
    {
        $meta = $this->createMock(ClassMetadata::class);

        $meta->expects($this->once())
            ->method('getName')
            ->willReturn('nothingrelated');

        $em = $this->createMock(ObjectManager::class);

        $em->expects($this->once())
            ->method('getClassMetadata')
            ->with('superclass')
            ->willReturn($meta);

        $registry = $this->createMock(ManagerRegistry::class);

        $registry->expects($this->once())
            ->method('getManagers')
            ->willReturn([
                'default' => null,
            ]);

        $registry->expects($this->once())
            ->method('getManagerForClass')
            ->with('superclass')
            ->willReturn($em);

        $params = new ParamConverter([
            'class' => 'superclass',
        ]);
        $converter = new UsernameFeedTokenConverter($registry);

        $this->assertFalse($converter->supports($params));
    }

    public function testSupportsWithGoodClass(): void
    {
        $meta = $this->createMock(ClassMetadata::class);

        $meta->expects($this->once())
            ->method('getName')
            ->willReturn(User::class);

        $em = $this->createMock(ObjectManager::class);

        $em->expects($this->once())
            ->method('getClassMetadata')
            ->with(User::class)
            ->willReturn($meta);

        $registry = $this->createMock(ManagerRegistry::class);

        $registry->expects($this->once())
            ->method('getManagers')
            ->willReturn([
                'default' => null,
            ]);

        $registry->expects($this->once())
            ->method('getManagerForClass')
            ->with(User::class)
            ->willReturn($em);

        $params = new ParamConverter([
            'class' => User::class,
        ]);
        $converter = new UsernameFeedTokenConverter($registry);

        $this->assertTrue($converter->supports($params));
    }

    public function testApplyEmptyRequest(): void
    {
        $params = new ParamConverter([]);
        $converter = new UsernameFeedTokenConverter();

        $res = $converter->apply(new Request(), $params);

        $this->assertFalse($res);
    }

    public function testApplyUserNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('User not found');

        $repo = $this->createMock(UserRepository::class);

        $repo->expects($this->once())
            ->method('findOneByUsernameAndFeedToken')
            ->with('test', 'test')
            ->willReturn(null);

        $em = $this->createMock(ObjectManager::class);

        $em->expects($this->once())
            ->method('getRepository')
            ->with(User::class)
            ->willReturn($repo);

        $registry = $this->createMock(ManagerRegistry::class);

        $registry->expects($this->once())
            ->method('getManagerForClass')
            ->with(User::class)
            ->willReturn($em);

        $params = new ParamConverter([
            'class' => User::class,
        ]);
        $converter = new UsernameFeedTokenConverter($registry);
        $request = new Request([], [], [
            'username' => 'test',
            'token' => 'test',
        ]);

        $converter->apply($request, $params);
    }

    public function testApplyUserFound(): void
    {
        $user = new User();

        $repo = $this->createMock(UserRepository::class);

        $repo->expects($this->once())
            ->method('findOneByUsernameAndFeedtoken')
            ->with('test', 'test')
            ->willReturn($user);

        $em = $this->createMock(ObjectManager::class);

        $em->expects($this->once())
            ->method('getRepository')
            ->with(User::class)
            ->willReturn($repo);

        $registry = $this->createMock(ManagerRegistry::class);

        $registry->expects($this->once())
            ->method('getManagerForClass')
            ->with(User::class)
            ->willReturn($em);

        $params = new ParamConverter([
            'class' => User::class,
            'name' => 'user',
        ]);
        $converter = new UsernameFeedTokenConverter($registry);
        $request = new Request([], [], [
            'username' => 'test',
            'token' => 'test',
        ]);

        $converter->apply($request, $params);

        $this->assertSame($user, $request->attributes->get('user'));
    }
}
