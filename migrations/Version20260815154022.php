<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260815154022 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE edi (id INT AUTO_INCREMENT NOT NULL, material VARCHAR(100) NOT NULL, project_name VARCHAR(255) DEFAULT NULL, customer_name VARCHAR(255) DEFAULT NULL, planner VARCHAR(100) DEFAULT NULL, backlog INT DEFAULT 0 NOT NULL, week INT NOT NULL, quantity INT DEFAULT 0 NOT NULL, imported_at DATETIME NOT NULL, INDEX idx_edi_material (material), INDEX idx_edi_week (week), UNIQUE INDEX uq_edi_mat_week (material, week), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE edi_weekly_quantity ADD CONSTRAINT FK_EF1AC5DE3ED95335 FOREIGN KEY (edi_line_id) REFERENCES edi_line (id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE edi');
        $this->addSql('ALTER TABLE edi_weekly_quantity DROP FOREIGN KEY FK_EF1AC5DE3ED95335');
    }
}
