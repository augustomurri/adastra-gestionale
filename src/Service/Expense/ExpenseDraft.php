<?php

namespace App\Service\Expense;

/** Quello che l'AI ha letto dal documento. I campi non trovati restano null. */
final class ExpenseDraft
{
    public function __construct(
        public readonly ?string $supplier = null,
        public readonly ?\DateTimeImmutable $date = null,
        public readonly ?string $documentNumber = null,
        public readonly ?string $description = null,
        public readonly ?string $total = null,
        public readonly ?string $vat = null,
        public readonly ?string $category = null,
        public readonly ?string $currency = null,
    ) {
    }

    /** @param array<string, mixed> $data risposta JSON del modello */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key, int $max): ?string => ($v = mb_substr(trim((string) ($data[$key] ?? '')), 0, $max)) !== '' ? $v : null;
        $money = static function (string $key) use ($data): ?string {
            $v = $data[$key] ?? null;

            return is_numeric($v) && $v >= 0 && $v < 10_000_000 ? number_format((float) $v, 2, '.', '') : null;
        };
        $rawDate = (string) ($data['date'] ?? '');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate);
        if (!$date || $date->format('Y-m-d') !== $rawDate || $date > new \DateTimeImmutable('+1 day') || $date < new \DateTimeImmutable('-15 years')) {
            $date = null;
        }
        $total = $money('total');
        $vat = $money('vat');
        if ($total !== null && $vat !== null && bccomp($vat, $total, 2) > 0) {
            $vat = null;
        }

        return new self($text('supplier', 200), $date, $text('document_number', 60), $text('description', 300), $total === '0.00' ? null : $total, $vat, $text('category', 80), $text('currency', 3));
    }
}
