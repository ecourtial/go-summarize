<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Auto-summarization: summary batches, new page fields and statuses, Messenger table.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE summary_batches (id BIGINT AUTO_INCREMENT NOT NULL, provider VARCHAR(50) NOT NULL, provider_batch_id VARCHAR(255) NOT NULL, input_file_id VARCHAR(255) NOT NULL, status VARCHAR(50) NOT NULL, page_count INT NOT NULL, finished_at DATETIME DEFAULT NULL, updated_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_8FFE8B48BBDCD093 (provider_batch_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');

        $this->addSql('ALTER TABLE pages ADD content LONGTEXT DEFAULT NULL, ADD summary LONGTEXT DEFAULT NULL, ADD processing_attempts INT DEFAULT 0 NOT NULL, ADD last_error VARCHAR(255) DEFAULT NULL, ADD summary_batch_id BIGINT DEFAULT NULL, CHANGE status status ENUM(\'PENDING\', \'DISCARDED\', \'TO_READ\', \'TO_SUMMARIZE\', \'DONE\', \'PENDING_CONTENT_EXTRACTION\', \'CONTENT_EXTRACTED\', \'PENDING_SUMMARY\', \'SUMMARY_FAILED\') NOT NULL');
        $this->addSql('ALTER TABLE pages ADD CONSTRAINT FK_2074E5757984E778 FOREIGN KEY (summary_batch_id) REFERENCES summary_batches (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_2074E5757984E778 ON pages (summary_batch_id)');
        $this->addSql('CREATE INDEX IDX_2074E5757B00651C ON pages (status)');

        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, headers LONGTEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE messenger_messages');

        // Pages in an intermediate status go back to the status set by the user.
        $this->addSql('UPDATE pages SET status = \'TO_SUMMARIZE\' WHERE status IN (\'PENDING_CONTENT_EXTRACTION\', \'CONTENT_EXTRACTED\', \'PENDING_SUMMARY\', \'SUMMARY_FAILED\')');

        $this->addSql('ALTER TABLE pages DROP FOREIGN KEY FK_2074E5757984E778');
        $this->addSql('DROP INDEX IDX_2074E5757984E778 ON pages');
        $this->addSql('DROP INDEX IDX_2074E5757B00651C ON pages');
        $this->addSql('ALTER TABLE pages DROP content, DROP summary, DROP processing_attempts, DROP last_error, DROP summary_batch_id, CHANGE status status ENUM(\'PENDING\', \'DISCARDED\', \'TO_READ\', \'TO_SUMMARIZE\', \'DONE\') NOT NULL');

        $this->addSql('DROP TABLE summary_batches');
    }
}
