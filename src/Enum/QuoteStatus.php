<?php

namespace App\Enum;

enum QuoteStatus: string
{
    case Draft = 'bozza';
    case Sent = 'inviato';
    case Accepted = 'accettato';
    case Rejected = 'rifiutato';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Bozza',
            self::Sent => 'Inviato',
            self::Accepted => 'Accettato',
            self::Rejected => 'Rifiutato',
        };
    }
}
