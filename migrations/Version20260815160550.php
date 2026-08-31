<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260815160550 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE edi DROP project_name, DROP customer_name, DROP planner, DROP backlog');
        $this->addSql('ALTER TABLE edi_weekly_quantity ADD CONSTRAINT FK_EF1AC5DE3ED95335 FOREIGN KEY (edi_line_id) REFERENCES edi_line (id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE edi ADD project_name VARCHAR(255) DEFAULT NULL, ADD customer_name VARCHAR(255) DEFAULT NULL, ADD planner VARCHAR(100) DEFAULT NULL, ADD backlog INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE edi_weekly_quantity DROP FOREIGN KEY FK_EF1AC5DE3ED95335');
    }
}
