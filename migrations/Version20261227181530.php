<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261227181530 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE expense (id INT AUTO_INCREMENT NOT NULL, date DATE NOT NULL, supplier VARCHAR(200) DEFAULT NULL, description VARCHAR(300) DEFAULT NULL, document_number VARCHAR(60) DEFAULT NULL, gross_amount NUMERIC(12, 2) NOT NULL, vat_amount NUMERIC(12, 2) NOT NULL, notes LONGTEXT DEFAULT NULL, stored_file VARCHAR(80) DEFAULT NULL, original_file VARCHAR(200) DEFAULT NULL, mime_type VARCHAR(40) DEFAULT NULL, to_review TINYINT NOT NULL, created_at DATETIME NOT NULL, category_id INT DEFAULT NULL, customer_id INT DEFAULT NULL, INDEX IDX_2D3A8DA6AA9E377A (date), INDEX IDX_2D3A8DA612469DE2 (category_id), INDEX IDX_2D3A8DA69395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE expense_category (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, active TINYINT NOT NULL, UNIQUE INDEX UNIQ_C02DDB385E237E06 (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE expense ADD CONSTRAINT FK_2D3A8DA612469DE2 FOREIGN KEY (category_id) REFERENCES expense_category (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE expense ADD CONSTRAINT FK_2D3A8DA69395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE SET NULL');
        foreach (['Software e abbonamenti', 'Hosting e domini', 'Pubblicità e marketing', 'Attrezzatura e hardware', 'Viaggi e trasferte', 'Ristoranti e rappresentanza', 'Carburante e auto', 'Telefonia e internet', 'Consulenze e collaboratori', 'Cancelleria e ufficio', 'Formazione', 'Imposte e bolli', 'Altro'] as $name) {
            $this->addSql('INSERT INTO expense_category (name, active) VALUES (?, 1)', [$name]);
        }
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE expense DROP FOREIGN KEY FK_2D3A8DA612469DE2');
        $this->addSql('ALTER TABLE expense DROP FOREIGN KEY FK_2D3A8DA69395C3F3');
        $this->addSql('DROP TABLE expense');
        $this->addSql('DROP TABLE expense_category');
    }
}
