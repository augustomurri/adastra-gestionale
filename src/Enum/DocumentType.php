<?php

namespace App\Enum;

/** Tipo documento FatturaPA. */
enum DocumentType: string
{
    case Invoice = 'TD01';
    case CreditNote = 'TD04';

    public function label(): string
    {
        return $this === self::Invoice ? 'Fattura' : 'Nota di credito';
    }
}
