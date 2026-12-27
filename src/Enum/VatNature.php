<?php

namespace App\Enum;

/** Natura dell'operazione per le righe con IVA a zero (FatturaPA). */
enum VatNature: string
{
    case N1 = 'N1';
    case N2_1 = 'N2.1';
    case N2_2 = 'N2.2';
    case N3_1 = 'N3.1';
    case N3_2 = 'N3.2';
    case N3_5 = 'N3.5';
    case N3_6 = 'N3.6';
    case N4 = 'N4';
    case N5 = 'N5';
    case N6_3 = 'N6.3';
    case N6_7 = 'N6.7';
    case N6_9 = 'N6.9';
    case N7 = 'N7';

    public function label(): string
    {
        return $this->value.' – '.match ($this) {
            self::N1 => 'Escluse ex art. 15',
            self::N2_1 => 'Non soggette, artt. da 7 a 7-septies',
            self::N2_2 => 'Non soggette, altri casi',
            self::N3_1 => 'Non imponibili, esportazioni',
            self::N3_2 => 'Non imponibili, cessioni intracomunitarie',
            self::N3_5 => 'Non imponibili, dichiarazioni d\'intento',
            self::N3_6 => 'Non imponibili, altre operazioni',
            self::N4 => 'Esenti',
            self::N5 => 'Regime del margine',
            self::N6_3 => 'Inversione contabile, subappalto edilizia',
            self::N6_7 => 'Inversione contabile, comparto edile e connessi',
            self::N6_9 => 'Inversione contabile, altri casi',
            self::N7 => 'IVA assolta in altro Stato UE',
        };
    }

    /** Riferimento normativo stampato in fattura (obbligatorio nel riepilogo IVA). */
    public function legalReference(): string
    {
        return match ($this) {
            self::N1 => 'Escluso art. 15 DPR 633/72',
            self::N2_1 => 'Non soggetto artt. 7 - 7-septies DPR 633/72',
            self::N2_2 => 'Operazione non soggetta a IVA',
            self::N3_1 => 'Non imponibile art. 8 DPR 633/72',
            self::N3_2 => 'Non imponibile art. 41 DL 331/93',
            self::N3_5 => 'Non imponibile art. 8 c.1 lett. c) DPR 633/72',
            self::N3_6 => 'Non imponibile DPR 633/72',
            self::N4 => 'Esente art. 10 DPR 633/72',
            self::N5 => 'Regime del margine DL 41/95',
            self::N6_3 => 'Inversione contabile art. 17 c.6 lett. a) DPR 633/72',
            self::N6_7 => 'Inversione contabile art. 17 c.6 lett. a-ter) DPR 633/72',
            self::N6_9 => 'Inversione contabile art. 17 DPR 633/72',
            self::N7 => 'IVA assolta in altro Stato UE',
        };
    }

    /** L'imposta di bollo da 2 € si applica alle operazioni senza IVA sopra 77,47 € (non al reverse charge). */
    public function subjectToStampDuty(): bool
    {
        return in_array($this, [self::N1, self::N2_1, self::N2_2, self::N3_5, self::N3_6, self::N4], true);
    }
}
