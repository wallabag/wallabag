<?php

namespace Tests\Wallabag\CoreBundle\Operator\PHP;

use PHPUnit\Framework\TestCase;
use Wallabag\CoreBundle\Operator\PHP\NotMatches;

class NotMatchesTest extends TestCase
{
    /**
     * @dataProvider provideSubjects
     */
    public function testNotMatches(string $subject, ?string $pattern, bool $expected): void
    {
        $this->assertSame($expected, (new NotMatches())($subject, $pattern));
    }

    public static function provideSubjects(): iterable
    {
        yield 'ASCII, different case' => ['PHP news', 'php', false];
        yield 'accented, same case' => ['Une école', 'école', false];
        yield 'accented, different case' => ['École de musique', 'école', false];
        yield 'Cyrillic, different case' => ['Москва сегодня', 'МОСКВА', false];
        yield 'Greek, different case' => ['ΑΘΗΝΑ', 'αθηνα', false];
        yield 'pattern not in subject' => ['École de musique', 'cinéma', true];
        yield 'accents are significant' => ['Ecole de musique', 'école', true];
        // same as stripos(), which finds an empty string since PHP 8
        yield 'empty pattern' => ['PHP news', '', \PHP_VERSION_ID < 80000];
        yield 'pattern from a field without a value' => ['PHP news', null, \PHP_VERSION_ID < 80000];
    }
}
