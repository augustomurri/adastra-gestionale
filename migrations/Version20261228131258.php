<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228131258 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE app_user ADD totp_secret LONGTEXT DEFAULT NULL, ADD totp_enabled_at DATETIME DEFAULT NULL, ADD totp_last_step INT DEFAULT NULL, ADD totp_recovery_codes JSON DEFAULT NULL, ADD totp_invite_dismissed_at DATETIME DEFAULT NULL');
        $this->addSql("UPDATE app_user SET totp_recovery_codes = '[]'");
        $this->addSql('ALTER TABLE app_user MODIFY totp_recovery_codes JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE app_user DROP totp_secret, DROP totp_enabled_at, DROP totp_last_step, DROP totp_recovery_codes, DROP totp_invite_dismissed_at');
    }
}
