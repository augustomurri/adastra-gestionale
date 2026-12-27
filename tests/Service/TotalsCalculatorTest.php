<?php

namespace App\Tests\Service;

use App\Entity\Invoice;
use App\Enum\VatNature;
use App\Service\TotalsCalculator;
use App\Util\Money;
use PHPUnit\Framework\TestCase;

class TotalsCalculatorTest extends TestCase
{
    private function invoice(array $lines): Invoice
    {
        $invoice = new Invoice();
        foreach ($lines as [$qty, $price, $discount, $vat, $nature]) {
            $line = $invoice->newLine();
            $line->description = 'x';
            $line->quantity = $qty;
            $line->unitPrice = $price;
            $line->discount = $discount;
            $line->vatRate = $vat;
            $line->nature = $nature;
            $invoice->addLine($line);
        }

        return $invoice;
    }

    public function testVatIsComputedPerRateOnTheSummedTaxable(): void
    {
        // Tre righe da 0,33 €: IVA riga per riga darebbe 0,07 × 3 = 0,21; sul totale 0,99 è 0,22
        $t = (new TotalsCalculator())->compute($this->invoice([
            ['1.000', '0.3300', '0.00', '22.00', null],
            ['1.000', '0.3300', '0.00', '22.00', null],
            ['1.000', '0.3300', '0.00', '22.00', null],
        ]));
        self::assertSame('0.99', $t->net);
        self::assertSame('0.22', $t->vat);
        self::assertSame('1.21', $t->gross);
        self::assertCount(1, $t->summary);
    }

    public function testDiscountMixedRatesAndRounding(): void
    {
        $t = (new TotalsCalculator())->compute($this->invoice([
            ['2.500', '120.0000', '10.00', '22.00', null], // 270,00
            ['3.000', '33.3350', '0.00', '10.00', null],   // 100,005 → 100,01
        ]));
        self::assertSame('370.01', $t->net);
        self::assertSame('69.40', $t->vat); // 59,40 + 10,00
        self::assertSame('439.41', $t->gross);
        self::assertSame('439.41', $t->due);
        self::assertFalse($t->stampDuty);
    }

    public function testSplitPaymentLeavesVatOutOfTheAmountDue(): void
    {
        $invoice = $this->invoice([['1.000', '1000.0000', '0.00', '22.00', null]]);
        $invoice->splitPayment = true;
        $t = (new TotalsCalculator())->apply($invoice);
        self::assertSame('1220.00', $t->gross);
        self::assertSame('1000.00', $t->due);
        self::assertSame('1000.00', $invoice->amountDue);
    }

    public function testStampDutyOnlyAboveThresholdAndNotForReverseCharge(): void
    {
        $calc = new TotalsCalculator();
        self::assertTrue($calc->compute($this->invoice([['1.000', '100.0000', '0.00', '0.00', VatNature::N4]]))->stampDuty);
        self::assertFalse($calc->compute($this->invoice([['1.000', '77.4700', '0.00', '0.00', VatNature::N4]]))->stampDuty);
        self::assertFalse($calc->compute($this->invoice([['1.000', '500.0000', '0.00', '0.00', VatNature::N6_7]]))->stampDuty);
    }

    public function testMoneyParsing(): void
    {
        self::assertSame('1234.50', Money::parse('1.234,50'));
        self::assertSame('1234.50', Money::parse('1234.5'));
        self::assertSame('0.0850', Money::parse('0,085', 4));
        self::assertSame('1.000', Money::parse('', 3, '1'));
        self::assertSame('-10.00', Money::parse('-10'));
        self::assertSame('2.35', Money::round('2.345'));
        self::assertSame('-2.35', Money::round('-2.345'));
    }
}
