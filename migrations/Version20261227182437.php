<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261227182437 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE oauth_client (id INT AUTO_INCREMENT NOT NULL, client_id VARCHAR(64) NOT NULL, name VARCHAR(120) NOT NULL, redirect_uris JSON NOT NULL, secret_hash VARCHAR(64) DEFAULT NULL, registered_from VARCHAR(45) NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_AD73274D19EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_code (id INT AUTO_INCREMENT NOT NULL, code_hash VARCHAR(64) NOT NULL, redirect_uri VARCHAR(500) NOT NULL, code_challenge VARCHAR(128) NOT NULL, expires_at DATETIME NOT NULL, client_id INT NOT NULL, user_id INT NOT NULL, UNIQUE INDEX UNIQ_7C5CF309E7530879 (code_hash), INDEX IDX_7C5CF30919EB6921 (client_id), INDEX IDX_7C5CF309A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_token (id INT AUTO_INCREMENT NOT NULL, access_hash VARCHAR(64) NOT NULL, refresh_hash VARCHAR(64) NOT NULL, access_expires_at DATETIME NOT NULL, refresh_expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, client_id INT NOT NULL, user_id INT NOT NULL, UNIQUE INDEX UNIQ_D8344B2A276104BE (access_hash), UNIQUE INDEX UNIQ_D8344B2A7B1870FA (refresh_hash), INDEX IDX_D8344B2A19EB6921 (client_id), INDEX IDX_D8344B2AA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE oauth_code ADD CONSTRAINT FK_7C5CF30919EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_code ADD CONSTRAINT FK_7C5CF309A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_token ADD CONSTRAINT FK_D8344B2A19EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_token ADD CONSTRAINT FK_D8344B2AA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE oauth_code DROP FOREIGN KEY FK_7C5CF30919EB6921');
        $this->addSql('ALTER TABLE oauth_code DROP FOREIGN KEY FK_7C5CF309A76ED395');
        $this->addSql('ALTER TABLE oauth_token DROP FOREIGN KEY FK_D8344B2A19EB6921');
        $this->addSql('ALTER TABLE oauth_token DROP FOREIGN KEY FK_D8344B2AA76ED395');
        $this->addSql('DROP TABLE oauth_client');
        $this->addSql('DROP TABLE oauth_code');
        $this->addSql('DROP TABLE oauth_token');
    }
}
