<?php

namespace Wallabag\Tests\Unit\Operator\PHP;

use PHPUnit\Framework\TestCase;
use Wallabag\Operator\PHP\Matches;

final class MatchesTest extends TestCase
{
    /**
     * @dataProvider provideSubjects
     */
    public function testMatches(?string $subject, string $pattern, bool $expected): void
    {
        $this->assertSame($expected, (new Matches())($subject, $pattern));
    }

    public static function provideSubjects(): iterable
    {
        yield 'ASCII, different case' => ['PHP news', 'php', true];
        yield 'accented, same case' => ['Une école', 'école', true];
        yield 'accented, different case' => ['École de musique', 'école', true];
        yield 'Cyrillic, different case' => ['Москва сегодня', 'МОСКВА', true];
        yield 'Greek, different case' => ['ΑΘΗΝΑ', 'αθηνα', true];
        yield 'pattern not in subject' => ['École de musique', 'cinéma', false];
        yield 'accents are significant' => ['Ecole de musique', 'école', false];
        yield 'no subject' => [null, 'php', false];
    }
}
