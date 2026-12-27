<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261227184120 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE payment (id INT AUTO_INCREMENT NOT NULL, amount NUMERIC(14, 2) NOT NULL, date DATE NOT NULL, method VARCHAR(4) NOT NULL, transaction_id VARCHAR(100) DEFAULT NULL, notes LONGTEXT DEFAULT NULL, recorded_by VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, invoice_id INT NOT NULL, INDEX IDX_6D28840DAA9E377A (date), INDEX IDX_6D28840D2989F1FD (invoice_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840D2989F1FD FOREIGN KEY (invoice_id) REFERENCES invoice (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE invoice ADD settled_amount NUMERIC(14, 2) DEFAULT \'0.00\' NOT NULL');
        // Gli incassi già segnati diventano pagamenti nello storico
        $this->addSql("INSERT INTO payment (invoice_id, amount, date, method, created_at) SELECT id, amount_due, paid_at, payment_method, NOW() FROM invoice WHERE paid_at IS NOT NULL");
        $this->addSql('UPDATE invoice SET settled_amount = amount_due WHERE paid_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE payment DROP FOREIGN KEY FK_6D28840D2989F1FD');
        $this->addSql('DROP TABLE payment');
        $this->addSql('ALTER TABLE invoice DROP settled_amount');
    }
}
