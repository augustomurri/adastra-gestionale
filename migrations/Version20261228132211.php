<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228132211 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE company ADD smtp_host VARCHAR(190) DEFAULT NULL, ADD smtp_port INT DEFAULT NULL, ADD smtp_encryption VARCHAR(4) DEFAULT NULL, ADD smtp_username VARCHAR(190) DEFAULT NULL, ADD smtp_password LONGTEXT DEFAULT NULL, ADD smtp_from_email VARCHAR(190) DEFAULT NULL, ADD smtp_from_name VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE company DROP smtp_host, DROP smtp_port, DROP smtp_encryption, DROP smtp_username, DROP smtp_password, DROP smtp_from_email, DROP smtp_from_name');
    }
}
