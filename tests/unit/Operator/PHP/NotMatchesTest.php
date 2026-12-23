<?php

namespace Wallabag\Tests\Unit\Operator\PHP;

use PHPUnit\Framework\TestCase;
use Wallabag\Operator\PHP\NotMatches;

final class NotMatchesTest extends TestCase
{
    /**
     * @dataProvider provideSubjects
     */
    public function testNotMatches(?string $subject, string $pattern, bool $expected): void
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
        yield 'no subject' => [null, 'php', true];
    }
}
