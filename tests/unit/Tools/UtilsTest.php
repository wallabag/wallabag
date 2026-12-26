<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Wallabag\Tools\Utils;

final class UtilsTest extends TestCase
{
    public function testReadingTimeRespectsBlockBoundaries(): void
    {
        $words = array_fill(0, Utils::DEFAULT_WORDS_PER_MINUTE, 'word');

        static::assertSame(1, Utils::getReadingTime('<p>' . implode('</p><p>', $words) . '</p>'));
        static::assertSame(1, Utils::getReadingTime(implode('<br />', $words)));
        static::assertSame(0, Utils::getReadingTime(implode('<em>x</em>', $words)));
    }

    /**
     * @dataProvider examples
     */
    public function testCorrectWordsCountForDifferentLanguages($filename, $text, $expectedCount): void
    {
        static::assertSame($expectedCount, Utils::getReadingTime($text), 'Reading time for: ' . $filename);
    }

    public static function examples(): array
    {
        $examples = [];
        $finder = (new Finder())->in(__DIR__ . '/../../Tools/samples');

        foreach ($finder->getIterator() as $file) {
            preg_match('/-----CONTENT-----\s*(.*?)\s*-----READING_TIME-----\s*(.*)/sx', $file->getContents(), $match);

            if (3 !== \count($match)) {
                throw new \Exception('Sample file "' . $file->getRelativePathname() . '" as wrong definition, see README.');
            }

            $examples[] = [
                $file->getRelativePathname(),
                $match[1], // content
                (int) $match[2], // reading time
            ];
        }

        return $examples;
    }
}
