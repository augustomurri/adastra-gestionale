<?php

namespace App\Enum;

/** Stato della fattura verso il Sistema di Interscambio. */
enum SdiStatus: string
{
    case None = 'non_inviata';
    case Sent = 'inviata';
    case Delivered = 'consegnata';
    case NotDelivered = 'mancata_consegna';
    case Rejected = 'scartata';
    case Accepted = 'accettata';
    case Declined = 'rifiutata';
    case Error = 'errore';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Non inviata',
            self::Sent => 'Inviata a SDI',
            self::Delivered => 'Consegnata',
            self::NotDelivered => 'Mancata consegna',
            self::Rejected => 'Scartata da SDI',
            self::Accepted => 'Accettata (PA)',
            self::Declined => 'Rifiutata (PA)',
            self::Error => 'Errore di invio',
        };
    }

    /** La fattura va corretta e inviata di nuovo. */
    public function canResend(): bool
    {
        return in_array($this, [self::None, self::Rejected, self::Error], true);
    }

    /** Stato definitivo: non serve più chiedere aggiornamenti. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::NotDelivered, self::Rejected, self::Accepted, self::Declined], true);
    }
}
