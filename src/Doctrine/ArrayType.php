<?php

namespace Wallabag\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Replaces Doctrine's `array` type, which throws when the stored payload
 * cannot be unserialized.
 *
 * A single entry whose `headers` (or `published_by`) column holds a value
 * PHP cannot unserialize - typically because the response header contained
 * binary bytes and the length prefix no longer matches - makes every API
 * page, listing and export that loads it fail with a 500. Reading such a
 * value as an empty array keeps the row usable and lets the entry be
 * re-fetched or deleted through the UI.
 */
class ArrayType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getClobTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue($value, AbstractPlatform $platform): string
    {
        return serialize($value);
    }

    public function convertToPHPValue($value, AbstractPlatform $platform): ?array
    {
        if (null === $value) {
            return null;
        }

        $value = \is_resource($value) ? stream_get_contents($value) : $value;

        if ('' === $value) {
            return [];
        }

        $decoded = @unserialize($value);

        if (false === $decoded && 'b:0;' !== $value) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }

    public function getName(): string
    {
        return 'array';
    }

    public function requiresSQLCommentHint(AbstractPlatform $platform): bool
    {
        return true;
    }
}
