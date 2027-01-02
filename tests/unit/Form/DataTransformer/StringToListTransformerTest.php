<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Form\DataTransformer;

use PHPUnit\Framework\TestCase;
use Wallabag\Form\DataTransformer\StringToListTransformer;

final class StringToListTransformerTest extends TestCase
{
    /**
     * @dataProvider transformProvider
     */
    public function testTransformWithValidData(?array $inputData, string $expectedResult): void
    {
        $transformer = new StringToListTransformer();

        $this->assertSame($expectedResult, $transformer->transform($inputData));
    }

    public static function transformProvider(): array
    {
        return [
            [null, ''],
            [[], ''],
            [['single value'], 'single value'],
            [['first value', 'second value'], 'first value,second value'],
        ];
    }

    /**
     * @dataProvider reverseTransformProvider
     */
    public function testReverseTransformWithValidData(?string $inputData, ?array $expectedResult): void
    {
        $transformer = new StringToListTransformer();

        $this->assertSame($expectedResult, $transformer->reverseTransform($inputData));
    }

    public static function reverseTransformProvider(): array
    {
        return [
            [null, null],
            ['', []],
            ['single value', ['single value']],
            ['first value,second value', ['first value', 'second value']],
            ['first value,     second value', ['first value', 'second value']],
            ['first value,  ,  second value', ['first value', 'second value']],
        ];
    }
}
