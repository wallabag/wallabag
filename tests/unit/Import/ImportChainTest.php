<?php

declare(strict_types=1);

namespace Wallabag\Tests\Unit\Import;

use PHPUnit\Framework\TestCase;
use Wallabag\Import\ImportChain;
use Wallabag\Import\ImportInterface;

final class ImportChainTest extends TestCase
{
    public function testGetAll(): void
    {
        $import = $this->createMock(ImportInterface::class);

        $importChain = new ImportChain();
        $importChain->addImport($import, 'alias');

        $this->assertCount(1, $importChain->getAll());
        $this->assertSame($import, $importChain->getAll()['alias']);
    }
}
