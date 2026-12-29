<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Summary digest email: date the summary of a page was emailed.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages ADD summary_emailed_at DATETIME DEFAULT NULL');

        // Summaries produced before this feature are not emailed: the first digest only holds new ones.
        $this->addSql('UPDATE pages SET summary_emailed_at = NOW() WHERE summary IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages DROP summary_emailed_at');
    }
}
