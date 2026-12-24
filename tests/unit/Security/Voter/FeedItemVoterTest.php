<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Security\Voter;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Wallabag\Entity\FeedItem;
use Wallabag\Entity\FeedUrl;
use Wallabag\Entity\User;
use Wallabag\Security\Voter\FeedItemVoter;

final class FeedItemVoterTest extends TestCase
{
    /**
     * @dataProvider permissions
     */
    public function testOnlyTheOwnerCanUseEachPermission(string $permission): void
    {
        $owner = new User();
        $someoneElse = new User();
        $admin = new User();
        $admin->setRoles(['ROLE_SUPER_ADMIN']);
        $subject = new FeedItem(new FeedUrl($owner), 'https://example.org/article');
        $voter = new FeedItemVoter();

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($this->token($owner), $subject, [$permission]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->token($someoneElse), $subject, [$permission]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->token($admin), $subject, [$permission]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->token(null), $subject, [$permission]));
    }

    /**
     * @dataProvider permissions
     */
    public function testAbstainsForUnsupportedSubjectsAndAttributes(string $permission): void
    {
        $owner = new User();
        $subject = new FeedItem(new FeedUrl($owner), 'https://example.org/article');
        $voter = new FeedItemVoter();
        $token = $this->token($owner);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new \stdClass(), [$permission]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $subject, ['INVALID']));
    }

    public static function permissions(): iterable
    {
        yield 'dismiss' => ['DISMISS'];
        yield 'save' => ['SAVE'];
    }

    private function token(?User $user): TokenInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);

        return $token;
    }
}
