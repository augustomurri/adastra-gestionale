<?php

namespace App\Enum;

/** Tipo di accesso custodito nella cassaforte. */
enum VaultCategory: string
{
    case Hosting = 'hosting';
    case Domain = 'dominio';
    case Email = 'email';
    case Ftp = 'ftp';
    case Database = 'database';
    case Site = 'sito';
    case Social = 'social';
    case Other = 'altro';

    public function label(): string
    {
        return match ($this) {
            self::Hosting => 'Hosting / cPanel',
            self::Domain => 'Dominio (auth code)',
            self::Email => 'Posta elettronica',
            self::Ftp => 'FTP / SSH',
            self::Database => 'Database',
            self::Site => 'Sito / CMS',
            self::Social => 'Social e pubblicità',
            self::Other => 'Altro',
        };
    }
}
