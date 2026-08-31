<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260806135508 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE excel_file (id INT AUTO_INCREMENT NOT NULL, original_name VARCHAR(255) NOT NULL, stored_name VARCHAR(255) NOT NULL, file_size INT NOT NULL, file_index INT DEFAULT 1 NOT NULL, row_count INT DEFAULT NULL, column_count INT DEFAULT NULL, columns JSON DEFAULT NULL, stats JSON DEFAULT NULL, uploaded_at DATETIME NOT NULL, session_id INT NOT NULL, INDEX IDX_707B7CA2613FECDF (session_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE import_session (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(50) NOT NULL, summary LONGTEXT DEFAULT NULL, analysis_result JSON DEFAULT NULL, created_at DATETIME NOT NULL, analyzed_at DATETIME DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE excel_file ADD CONSTRAINT FK_707B7CA2613FECDF FOREIGN KEY (session_id) REFERENCES import_session (id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE excel_file DROP FOREIGN KEY FK_707B7CA2613FECDF');
        $this->addSql('DROP TABLE excel_file');
        $this->addSql('DROP TABLE import_session');
    }
}
