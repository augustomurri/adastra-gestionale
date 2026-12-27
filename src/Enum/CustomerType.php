<?php

namespace App\Enum;

enum CustomerType: string
{
    case Company = 'azienda';
    case PublicAdministration = 'pa';
    case Person = 'privato';

    public function label(): string
    {
        return match ($this) {
            self::Company => 'Azienda / professionista',
            self::PublicAdministration => 'Pubblica amministrazione',
            self::Person => 'Privato',
        };
    }
}
