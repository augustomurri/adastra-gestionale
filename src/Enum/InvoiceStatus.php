<?php

namespace App\Enum;

enum InvoiceStatus: string
{
    case Draft = 'bozza';
    case Issued = 'emessa';

    public function label(): string
    {
        return $this === self::Draft ? 'Bozza' : 'Emessa';
    }
}
