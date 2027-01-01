<?php

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Wallabag\Doctrine\WallabagMigration;

final class Version20261207120000 extends WallabagMigration
{
    public function getDescription(): string
    {
        return 'Remember which feed articles have a title generated from their description';
    }

    public function up(Schema $schema): void
    {
        $itemsTable = $schema->getTable($this->getTable('feed_item'));

        $this->skipIf($itemsTable->hasColumn('is_title_generated'), 'It seems that you already played this migration.');

        $comparator = $this->connection->createSchemaManager()->createComparator();
        $newTable = clone $itemsTable;
        $newTable->addColumn('is_title_generated', 'boolean', [
            'default' => false,
            'notnull' => true,
        ]);

        foreach ($this->platform->getAlterTableSQL($comparator->compareTables($itemsTable, $newTable)) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable($this->getTable('feed_item'))->dropColumn('is_title_generated');
    }
}
