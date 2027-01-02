<?php

namespace Tests\Wallabag\CoreBundle\Operator\PHP;

use PHPUnit\Framework\TestCase;
use Wallabag\CoreBundle\Operator\PHP\Matches;

class MatchesTest extends TestCase
{
    /**
     * @dataProvider provideSubjects
     */
    public function testMatches(string $subject, ?string $pattern, bool $expected): void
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
        // same as stripos(), which finds an empty string since PHP 8
        yield 'empty pattern' => ['PHP news', '', \PHP_VERSION_ID >= 80000];
        yield 'pattern from a field without a value' => ['PHP news', null, \PHP_VERSION_ID >= 80000];
    }
}
