<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261224141902 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE app_user (id INT AUTO_INCREMENT NOT NULL, email VARCHAR(180) NOT NULL, name VARCHAR(120) NOT NULL, password VARCHAR(255) NOT NULL, active TINYINT NOT NULL, UNIQUE INDEX UNIQ_88BDF3E9E7927C74 (email), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE company (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(200) NOT NULL, vat_number VARCHAR(11) NOT NULL, tax_code VARCHAR(16) NOT NULL, tax_regime VARCHAR(4) NOT NULL, address VARCHAR(200) NOT NULL, postal_code VARCHAR(5) NOT NULL, city VARCHAR(100) NOT NULL, province VARCHAR(2) NOT NULL, operational_address VARCHAR(200) DEFAULT NULL, rea_office VARCHAR(2) DEFAULT NULL, rea_number VARCHAR(20) DEFAULT NULL, share_capital NUMERIC(14, 2) DEFAULT NULL, single_shareholder TINYINT NOT NULL, email VARCHAR(180) DEFAULT NULL, pec VARCHAR(180) DEFAULT NULL, phone VARCHAR(40) DEFAULT NULL, website VARCHAR(120) DEFAULT NULL, iban VARCHAR(34) DEFAULT NULL, bank_name VARCHAR(120) DEFAULT NULL, default_vat_rate NUMERIC(5, 2) NOT NULL, default_payment_days SMALLINT NOT NULL, default_payment_method VARCHAR(4) NOT NULL, quote_validity_days SMALLINT NOT NULL, quote_terms LONGTEXT DEFAULT NULL, invoice_notes LONGTEXT DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE counter (id INT AUTO_INCREMENT NOT NULL, last_number INT NOT NULL, type VARCHAR(20) NOT NULL, year SMALLINT NOT NULL, UNIQUE INDEX UNIQ_C12294788CDE5729BB827337 (type, year), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE customer (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(10) NOT NULL, name VARCHAR(200) NOT NULL, country VARCHAR(2) NOT NULL, vat_number VARCHAR(28) DEFAULT NULL, tax_code VARCHAR(16) DEFAULT NULL, address VARCHAR(200) DEFAULT NULL, postal_code VARCHAR(10) DEFAULT NULL, city VARCHAR(100) DEFAULT NULL, province VARCHAR(2) DEFAULT NULL, sdi_code VARCHAR(7) DEFAULT NULL, pec VARCHAR(180) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, phone VARCHAR(40) DEFAULT NULL, contact_name VARCHAR(120) DEFAULT NULL, split_payment TINYINT NOT NULL, payment_days SMALLINT DEFAULT NULL, notes LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX IDX_81398E095E237E06 (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE invoice (id INT AUTO_INCREMENT NOT NULL, number INT DEFAULT NULL, year SMALLINT NOT NULL, date DATE NOT NULL, subject VARCHAR(200) DEFAULT NULL, notes LONGTEXT DEFAULT NULL, net_total NUMERIC(14, 2) NOT NULL, vat_total NUMERIC(14, 2) NOT NULL, gross_total NUMERIC(14, 2) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, type VARCHAR(4) NOT NULL, status VARCHAR(10) NOT NULL, payment_method VARCHAR(4) NOT NULL, due_date DATE DEFAULT NULL, split_payment TINYINT NOT NULL, stamp_duty TINYINT NOT NULL, amount_due NUMERIC(14, 2) NOT NULL, cig VARCHAR(15) DEFAULT NULL, cup VARCHAR(15) DEFAULT NULL, order_number VARCHAR(20) DEFAULT NULL, order_date DATE DEFAULT NULL, paid_at DATE DEFAULT NULL, customer_snapshot JSON DEFAULT NULL, issued_at DATETIME DEFAULT NULL, sdi_status VARCHAR(20) NOT NULL, sdi_id VARCHAR(80) DEFAULT NULL, sdi_file_name VARCHAR(60) DEFAULT NULL, sdi_message LONGTEXT DEFAULT NULL, sdi_sent_at DATETIME DEFAULT NULL, sdi_updated_at DATETIME DEFAULT NULL, sdi_attempts SMALLINT NOT NULL, customer_id INT NOT NULL, quote_id INT DEFAULT NULL, related_invoice_id INT DEFAULT NULL, INDEX IDX_906517448FE8ABEA (sdi_id), UNIQUE INDEX UNIQ_90651744BB82733796901F54 (year, number), INDEX IDX_906517449395C3F3 (customer_id), INDEX IDX_90651744DB805178 (quote_id), INDEX IDX_90651744A344F94D (related_invoice_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE invoice_line (id INT AUTO_INCREMENT NOT NULL, position SMALLINT NOT NULL, description LONGTEXT NOT NULL, quantity NUMERIC(12, 3) NOT NULL, unit VARCHAR(10) DEFAULT NULL, unit_price NUMERIC(14, 4) NOT NULL, discount NUMERIC(5, 2) NOT NULL, vat_rate NUMERIC(5, 2) NOT NULL, nature VARCHAR(5) DEFAULT NULL, invoice_id INT NOT NULL, INDEX IDX_D3D1D6932989F1FD (invoice_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE quote (id INT AUTO_INCREMENT NOT NULL, number INT DEFAULT NULL, year SMALLINT NOT NULL, date DATE NOT NULL, subject VARCHAR(200) DEFAULT NULL, notes LONGTEXT DEFAULT NULL, net_total NUMERIC(14, 2) NOT NULL, vat_total NUMERIC(14, 2) NOT NULL, gross_total NUMERIC(14, 2) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, status VARCHAR(10) NOT NULL, valid_until DATE DEFAULT NULL, terms LONGTEXT DEFAULT NULL, customer_id INT NOT NULL, UNIQUE INDEX UNIQ_6B71CBF4BB82733796901F54 (year, number), INDEX IDX_6B71CBF49395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE quote_line (id INT AUTO_INCREMENT NOT NULL, position SMALLINT NOT NULL, description LONGTEXT NOT NULL, quantity NUMERIC(12, 3) NOT NULL, unit VARCHAR(10) DEFAULT NULL, unit_price NUMERIC(14, 4) NOT NULL, discount NUMERIC(5, 2) NOT NULL, vat_rate NUMERIC(5, 2) NOT NULL, nature VARCHAR(5) DEFAULT NULL, quote_id INT NOT NULL, INDEX IDX_43F3EB7CDB805178 (quote_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE invoice ADD CONSTRAINT FK_906517449395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id)');
        $this->addSql('ALTER TABLE invoice ADD CONSTRAINT FK_90651744DB805178 FOREIGN KEY (quote_id) REFERENCES quote (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE invoice ADD CONSTRAINT FK_90651744A344F94D FOREIGN KEY (related_invoice_id) REFERENCES invoice (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE invoice_line ADD CONSTRAINT FK_D3D1D6932989F1FD FOREIGN KEY (invoice_id) REFERENCES invoice (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quote ADD CONSTRAINT FK_6B71CBF49395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id)');
        $this->addSql('ALTER TABLE quote_line ADD CONSTRAINT FK_43F3EB7CDB805178 FOREIGN KEY (quote_id) REFERENCES quote (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE invoice DROP FOREIGN KEY FK_906517449395C3F3');
        $this->addSql('ALTER TABLE invoice DROP FOREIGN KEY FK_90651744DB805178');
        $this->addSql('ALTER TABLE invoice DROP FOREIGN KEY FK_90651744A344F94D');
        $this->addSql('ALTER TABLE invoice_line DROP FOREIGN KEY FK_D3D1D6932989F1FD');
        $this->addSql('ALTER TABLE quote DROP FOREIGN KEY FK_6B71CBF49395C3F3');
        $this->addSql('ALTER TABLE quote_line DROP FOREIGN KEY FK_43F3EB7CDB805178');
        $this->addSql('DROP TABLE app_user');
        $this->addSql('DROP TABLE company');
        $this->addSql('DROP TABLE counter');
        $this->addSql('DROP TABLE customer');
        $this->addSql('DROP TABLE invoice');
        $this->addSql('DROP TABLE invoice_line');
        $this->addSql('DROP TABLE quote');
        $this->addSql('DROP TABLE quote_line');
    }
}
