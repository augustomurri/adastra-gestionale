<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261227180724 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE contract (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(200) NOT NULL, reference VARCHAR(60) DEFAULT NULL, status VARCHAR(10) NOT NULL, signed_at DATE DEFAULT NULL, start_date DATE DEFAULT NULL, end_date DATE DEFAULT NULL, notes LONGTEXT DEFAULT NULL, stored_file VARCHAR(80) DEFAULT NULL, original_file VARCHAR(200) DEFAULT NULL, created_at DATETIME NOT NULL, customer_id INT NOT NULL, quote_id INT DEFAULT NULL, INDEX IDX_E98F28599395C3F3 (customer_id), INDEX IDX_E98F2859DB805178 (quote_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE service (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, category VARCHAR(60) DEFAULT NULL, description VARCHAR(1000) NOT NULL, unit VARCHAR(10) DEFAULT NULL, unit_price NUMERIC(14, 4) NOT NULL, vat_rate NUMERIC(5, 2) NOT NULL, active TINYINT NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE vault_access_log (id INT AUTO_INCREMENT NOT NULL, action VARCHAR(20) NOT NULL, entry_title VARCHAR(160) NOT NULL, category VARCHAR(40) NOT NULL, customer_name VARCHAR(200) NOT NULL, user_name VARCHAR(120) NOT NULL, user_email VARCHAR(180) NOT NULL, staff TINYINT NOT NULL, ip VARCHAR(45) NOT NULL, user_agent VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, seen_at DATETIME DEFAULT NULL, entry_id INT DEFAULT NULL, customer_id INT DEFAULT NULL, user_id INT DEFAULT NULL, INDEX IDX_A1F37F218B8E8428 (created_at), INDEX IDX_A1F37F21DE907562426EF392 (seen_at, staff), INDEX IDX_A1F37F21BA364942 (entry_id), INDEX IDX_A1F37F219395C3F3 (customer_id), INDEX IDX_A1F37F21A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE vault_entry (id INT AUTO_INCREMENT NOT NULL, uid VARCHAR(32) NOT NULL, category VARCHAR(12) NOT NULL, title VARCHAR(160) NOT NULL, url VARCHAR(300) DEFAULT NULL, username VARCHAR(200) DEFAULT NULL, secret_cipher LONGTEXT NOT NULL, notes_cipher LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, customer_id INT NOT NULL, UNIQUE INDEX UNIQ_76B9510B539B0606 (uid), INDEX IDX_76B9510B9395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE contract ADD CONSTRAINT FK_E98F28599395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id)');
        $this->addSql('ALTER TABLE contract ADD CONSTRAINT FK_E98F2859DB805178 FOREIGN KEY (quote_id) REFERENCES quote (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE vault_access_log ADD CONSTRAINT FK_A1F37F21BA364942 FOREIGN KEY (entry_id) REFERENCES vault_entry (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE vault_access_log ADD CONSTRAINT FK_A1F37F219395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE vault_access_log ADD CONSTRAINT FK_A1F37F21A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE vault_entry ADD CONSTRAINT FK_76B9510B9395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE contract DROP FOREIGN KEY FK_E98F28599395C3F3');
        $this->addSql('ALTER TABLE contract DROP FOREIGN KEY FK_E98F2859DB805178');
        $this->addSql('ALTER TABLE vault_access_log DROP FOREIGN KEY FK_A1F37F21BA364942');
        $this->addSql('ALTER TABLE vault_access_log DROP FOREIGN KEY FK_A1F37F219395C3F3');
        $this->addSql('ALTER TABLE vault_access_log DROP FOREIGN KEY FK_A1F37F21A76ED395');
        $this->addSql('ALTER TABLE vault_entry DROP FOREIGN KEY FK_76B9510B9395C3F3');
        $this->addSql('DROP TABLE contract');
        $this->addSql('DROP TABLE service');
        $this->addSql('DROP TABLE vault_access_log');
        $this->addSql('DROP TABLE vault_entry');
    }
}
