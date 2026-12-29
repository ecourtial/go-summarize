<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Summary digest email: date a page to read was emailed.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages ADD to_read_emailed_at DATETIME DEFAULT NULL');

        // Pages marked TO_READ before this feature are not emailed: the first digest only holds new ones.
        $this->addSql('UPDATE pages SET to_read_emailed_at = NOW() WHERE status = \'TO_READ\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages DROP to_read_emailed_at');
    }
}
