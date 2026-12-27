<?php

namespace App\Service;

use App\Entity\AbstractDocument;
use App\Entity\Invoice;
use App\Util\Money;

class TotalsCalculator
{
    /** Soglia oltre la quale le operazioni senza IVA scontano il bollo da 2 €. */
    private const STAMP_DUTY_THRESHOLD = '77.47';

    public function compute(AbstractDocument $doc): Totals
    {
        $groups = [];
        foreach ($doc->getLines() as $line) {
            $key = $line->vatRate.'|'.($line->nature?->value ?? '');
            $groups[$key] ??= ['rate' => $line->vatRate, 'nature' => $line->nature, 'taxable' => '0.00'];
            $groups[$key]['taxable'] = bcadd($groups[$key]['taxable'], $line->net(), 2);
        }
        krsort($groups, SORT_NATURAL);

        $net = $vat = $exempt = '0.00';
        $summary = [];
        foreach ($groups as $g) {
            // L'imposta si calcola sull'imponibile totale dell'aliquota, non riga per riga (regola FatturaPA)
            $g['vat'] = Money::round(bcdiv(bcmul($g['taxable'], $g['rate'], 6), '100', 6));
            $net = bcadd($net, $g['taxable'], 2);
            $vat = bcadd($vat, $g['vat'], 2);
            if ($g['nature']?->subjectToStampDuty()) {
                $exempt = bcadd($exempt, $g['taxable'], 2);
            }
            $summary[] = $g;
        }

        $gross = bcadd($net, $vat, 2);
        $split = $doc instanceof Invoice && $doc->splitPayment;

        return new Totals(
            $summary,
            $net,
            $vat,
            $gross,
            $split ? $net : $gross,
            $doc instanceof Invoice && bccomp($exempt, self::STAMP_DUTY_THRESHOLD, 2) > 0,
        );
    }

    /** Ricalcola e salva i totali sul documento. */
    public function apply(AbstractDocument $doc): Totals
    {
        $t = $this->compute($doc);
        $doc->netTotal = $t->net;
        $doc->vatTotal = $t->vat;
        $doc->grossTotal = $t->gross;
        if ($doc instanceof Invoice) {
            $doc->amountDue = $t->due;
            $doc->stampDuty = $t->stampDuty;
        }

        return $t;
    }
}
