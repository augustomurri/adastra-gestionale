<?php

namespace App\Service;

use App\Entity\AbstractDocument;
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Quote;
use App\Enum\PaymentMethod;
use App\Enum\VatNature;
use App\Util\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Riporta sul preventivo o sulla fattura i dati inviati dal modulo (testata e righe) e li controlla. */
class DocumentFormHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ValidatorInterface $validator,
        private TotalsCalculator $totals,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return string[] errori da mostrare; vuoto se il documento è valido
     */
    public function handle(AbstractDocument $doc, array $data): array
    {
        $str = static function (string $key) use ($data): ?string {
            $v = trim((string) ($data[$key] ?? ''));

            return $v === '' ? null : $v;
        };
        $date = static function (string $key) use ($str): ?\DateTimeImmutable {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $str($key));

            return $d ?: null;
        };

        $doc->customer = ($id = (int) ($data['customer'] ?? 0)) ? $this->em->find(Customer::class, $id) : null;
        $doc->date = $date('date');
        $doc->subject = $str('subject');
        $doc->notes = $str('notes');
        if ($doc->date !== null && $doc->number === null) {
            $doc->year = (int) $doc->date->format('Y');
        }

        if ($doc instanceof Quote) {
            $doc->validUntil = $date('validUntil');
            $doc->terms = $str('terms');
        }
        if ($doc instanceof Invoice) {
            $doc->paymentMethod = PaymentMethod::tryFrom((string) ($data['paymentMethod'] ?? '')) ?? PaymentMethod::BankTransfer;
            $doc->dueDate = $date('dueDate');
            $doc->splitPayment = !empty($data['splitPayment']);
            $doc->cig = $str('cig');
            $doc->cup = $str('cup');
            $doc->orderNumber = $str('orderNumber');
            $doc->orderDate = $date('orderDate');
        }

        $this->syncLines($doc, is_array($data['lines'] ?? null) ? $data['lines'] : []);
        $this->totals->apply($doc);

        $errors = [];
        foreach ($this->validator->validate($doc) as $violation) {
            $errors[$violation->getMessage()] = (string) $violation->getMessage();
        }
        if ($doc->date !== null && $doc->number !== null && (int) $doc->date->format('Y') !== $doc->year) {
            $errors[] = sprintf('Il documento è numerato nel %d: la data deve restare in quell\'anno.', $doc->year);
        }

        return array_values($errors);
    }

    /** @param array<int|string, mixed> $rows */
    private function syncLines(AbstractDocument $doc, array $rows): void
    {
        $existing = $doc->getLines()->toArray();
        $doc->getLines()->clear();

        $position = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $price = Money::parse($row['unitPrice'] ?? '', 4);
            if ($description === '' && bccomp($price, '0', 4) === 0) {
                continue; // riga lasciata vuota
            }
            // Riusa gli oggetti riga già salvati, così l'ORM aggiorna invece di cancellare e ricreare
            $line = array_shift($existing) ?? $doc->newLine();
            $line->position = ++$position;
            $line->description = $description;
            $line->quantity = Money::parse($row['quantity'] ?? '', 3, '1');
            $unit = trim((string) ($row['unit'] ?? ''));
            $line->unit = $unit === '' ? null : mb_substr($unit, 0, 10);
            $line->unitPrice = $price;
            $line->discount = Money::parse($row['discount'] ?? '', 2);
            $line->vatRate = Money::parse($row['vatRate'] ?? '', 2);
            $line->nature = VatNature::tryFrom((string) ($row['nature'] ?? ''));
            $doc->getLines()->add($line);
        }
    }
}
