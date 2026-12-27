<?php

namespace App\Service;

use App\Enum\VatNature;

/** Totali di un documento, con il riepilogo per aliquota IVA. */
final class Totals
{
    /**
     * @param list<array{rate: string, nature: ?VatNature, taxable: string, vat: string}> $summary
     */
    public function __construct(
        public readonly array $summary,
        public readonly string $net,
        public readonly string $vat,
        public readonly string $gross,
        public readonly string $due,
        public readonly bool $stampDuty,
    ) {
    }
}
