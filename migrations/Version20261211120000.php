<?php

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Wallabag\Doctrine\WallabagMigration;

final class Version20261211120000 extends WallabagMigration
{
    public function getDescription(): string
    {
        return 'Add the Wayback Machine fallback setting';
    }

    public function up(Schema $schema): void
    {
        $setting = $this->connection->fetchOne('SELECT * FROM ' . $this->getTable('internal_setting') . " WHERE name = 'webarchive_enabled'");

        $this->skipIf(false !== $setting, 'It seems that you already played this migration.');

        $this->addSql('INSERT INTO ' . $this->getTable('internal_setting') . " (name, value, section) VALUES ('webarchive_enabled', 0, 'misc')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM ' . $this->getTable('internal_setting') . " WHERE name = 'webarchive_enabled'");
    }
}
