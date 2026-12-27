<?php

namespace App\Enum;

/** Modalità di pagamento FatturaPA (le più usate). */
enum PaymentMethod: string
{
    case BankTransfer = 'MP05';
    case Riba = 'MP12';
    case Cash = 'MP01';
    case Cheque = 'MP02';
    case Card = 'MP08';
    case DirectDebit = 'MP19';
    case PagoPa = 'MP23';

    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => 'Bonifico bancario',
            self::Riba => 'RiBa',
            self::Cash => 'Contanti',
            self::Cheque => 'Assegno',
            self::Card => 'Carta di pagamento',
            self::DirectDebit => 'Addebito diretto SEPA',
            self::PagoPa => 'PagoPA',
        };
    }
}
