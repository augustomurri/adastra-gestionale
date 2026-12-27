<?php

namespace App\Enum;

enum ContractStatus: string
{
    case Draft = 'bozza';
    case Signed = 'firmato';
    case Ended = 'concluso';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Bozza',
            self::Signed => 'Firmato',
            self::Ended => 'Concluso',
        };
    }
}
