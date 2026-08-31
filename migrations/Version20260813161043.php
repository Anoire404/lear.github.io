<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260813161043 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE edi_line (id INT AUTO_INCREMENT NOT NULL, root_material VARCHAR(100) NOT NULL, project_name VARCHAR(255) DEFAULT NULL, customer_name VARCHAR(255) DEFAULT NULL, backlog INT NOT NULL, imported_at DATETIME NOT NULL, INDEX idx_edi_root (root_material), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE edi_weekly_quantity (id INT AUTO_INCREMENT NOT NULL, week INT NOT NULL, quantity INT NOT NULL, edi_line_id INT NOT NULL, INDEX IDX_EF1AC5DE3ED95335 (edi_line_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE routing_step (id INT AUTO_INCREMENT NOT NULL, material_code VARCHAR(100) NOT NULL, root_material VARCHAR(100) NOT NULL, op_ac VARCHAR(20) NOT NULL, operation_text VARCHAR(255) DEFAULT NULL, nb_employees INT NOT NULL, pph DOUBLE PRECISION NOT NULL, short_text VARCHAR(255) DEFAULT NULL, work_ctr VARCHAR(50) DEFAULT NULL, imported_at DATETIME NOT NULL, INDEX idx_root_material (root_material), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE edi_weekly_quantity ADD CONSTRAINT FK_EF1AC5DE3ED95335 FOREIGN KEY (edi_line_id) REFERENCES edi_line (id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE edi_weekly_quantity DROP FOREIGN KEY FK_EF1AC5DE3ED95335');
        $this->addSql('DROP TABLE edi_line');
        $this->addSql('DROP TABLE edi_weekly_quantity');
        $this->addSql('DROP TABLE routing_step');
    }
}
