<?php

namespace Wallabag\Tests\Unit\Security;

use FOS\OAuthServerBundle\Model\AccessTokenManagerInterface;
use FOS\OAuthServerBundle\Model\AuthCodeManagerInterface;
use FOS\OAuthServerBundle\Model\ClientInterface;
use FOS\OAuthServerBundle\Model\ClientManagerInterface;
use FOS\OAuthServerBundle\Model\RefreshTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\MessageDigestPasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Wallabag\Entity\User;
use Wallabag\Security\OAuthStorage;

final class OAuthStorageTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        $this->user = new User();
        $this->user->setSalt('test-salt');
        $this->user->setPassword((new MessageDigestPasswordHasher())->hash('secret', 'test-salt'));
    }

    public function testAcceptsSaltedPassword(): void
    {
        $result = $this->createStorage()->checkUserCredentials($this->createStub(ClientInterface::class), 'bob', 'secret');

        $this->assertSame(['data' => $this->user], $result);
    }

    public function testRejectsWrongPassword(): void
    {
        $this->assertFalse($this->createStorage()->checkUserCredentials($this->createStub(ClientInterface::class), 'bob', 'wrong'));
    }

    public function testRejectsUnknownUser(): void
    {
        $this->assertFalse($this->createStorage()->checkUserCredentials($this->createStub(ClientInterface::class), 'unknown', 'secret'));
    }

    private function createStorage(): OAuthStorage
    {
        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider->method('loadUserByIdentifier')->willReturnCallback(
            fn (string $username): User => 'bob' === $username ? $this->user : throw new UserNotFoundException(),
        );

        return new OAuthStorage(
            $this->createStub(ClientManagerInterface::class),
            $this->createStub(AccessTokenManagerInterface::class),
            $this->createStub(RefreshTokenManagerInterface::class),
            $this->createStub(AuthCodeManagerInterface::class),
            $userProvider,
            new PasswordHasherFactory([User::class => new MessageDigestPasswordHasher()]),
        );
    }
}
