<?php

namespace Wallabag\Tests\Unit\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use PHPUnit\Framework\TestCase;
use Wallabag\Doctrine\ArrayType;

final class ArrayTypeTest extends TestCase
{
    private ArrayType $type;

    private AbstractPlatform $platform;

    protected function setUp(): void
    {
        if (!Type::hasType('array')) {
            Type::addType('array', ArrayType::class);
        }

        $this->type = new ArrayType();
        $this->platform = $this->createStub(AbstractPlatform::class);
    }

    public function testDecodesAStoredArray(): void
    {
        $headers = ['content-type' => 'text/html; charset=utf-8', 'etag' => '"abc"'];

        $this->assertSame($headers, $this->type->convertToPHPValue(serialize($headers), $this->platform));
    }

    public function testReturnsNullForNull(): void
    {
        $this->assertNull($this->type->convertToPHPValue(null, $this->platform));
    }

    public function testReturnsEmptyArrayForEmptyString(): void
    {
        $this->assertSame([], $this->type->convertToPHPValue('', $this->platform));
    }

    public function testReturnsEmptyArrayWhenTheValueCannotBeUnserialized(): void
    {
        // A header containing binary bytes leaves a length prefix that no
        // longer matches, which Doctrine's built-in array type turns into a
        // ConversionException that breaks every page loading the entry.
        $corrupt = 'a:1:{s:10:"set-cookie";s:8:"value-with-more-bytes";}';

        $this->assertSame([], $this->type->convertToPHPValue($corrupt, $this->platform));
    }

    public function testReturnsEmptyArrayWhenTheValueIsNotAnArray(): void
    {
        $this->assertSame([], $this->type->convertToPHPValue('b:1;', $this->platform));
    }

    public function testSerializesAnArray(): void
    {
        $headers = ['content-type' => 'text/html'];

        $this->assertSame(serialize($headers), $this->type->convertToDatabaseValue($headers, $this->platform));
    }

    public function testKeepsTheArrayTypeName(): void
    {
        $this->assertSame('array', $this->type->getName());
    }
}
