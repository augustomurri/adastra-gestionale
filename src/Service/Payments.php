<?php

namespace App\Service;

use App\Entity\Invoice;
use App\Entity\Payment;
use App\Enum\PaymentMethod;
use Doctrine\ORM\EntityManagerInterface;

/** Incassi delle fatture: registrazione, annullamento e ricalcolo di quanto resta da incassare. */
class Payments
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function register(Invoice $invoice, string $amount, \DateTimeImmutable $date, PaymentMethod $method, ?string $transactionId, ?string $notes, ?string $by): Payment
    {
        if ($invoice->isDraft()) {
            throw new \DomainException('Una bozza non si può incassare: prima va emessa.');
        }
        if ($invoice->isCreditNote()) {
            throw new \DomainException('Su una nota di credito non si registrano incassi.');
        }
        if (bccomp($amount, '0', 2) <= 0) {
            throw new \DomainException('Indica un importo maggiore di zero.');
        }
        if (bccomp($amount, $invoice->residual(), 2) > 0) {
            throw new \DomainException(sprintf('L\'importo supera quanto resta da incassare (%s €).', number_format((float) $invoice->residual(), 2, ',', '.')));
        }
        if ($date > new \DateTimeImmutable('today')) {
            throw new \DomainException('La data del pagamento è nel futuro.');
        }
        $payment = new Payment($invoice);
        $payment->amount = $amount;
        $payment->date = $date;
        $payment->method = $method;
        $payment->transactionId = $transactionId;
        $payment->notes = $notes;
        $payment->recordedBy = $by;
        $invoice->getPayments()->add($payment);
        $this->em->persist($payment);
        $this->refresh($invoice);
        $this->em->flush();

        return $payment;
    }

    public function remove(Payment $payment): void
    {
        $invoice = $payment->invoice;
        $invoice->getPayments()->removeElement($payment);
        $this->em->remove($payment);
        $this->refresh($invoice);
        $this->em->flush();
    }

    /** Ricalcola quanto è coperto e la data di saldo. Non salva: lo fa chi chiama. */
    public function refresh(Invoice $invoice): void
    {
        $invoice->settledAmount = bcadd($invoice->paidTotal(), $invoice->creditedTotal(), 2);
        if ($invoice->isDraft() || bccomp($invoice->residual(), '0', 2) > 0) {
            $invoice->paidAt = null;

            return;
        }
        $last = null;
        foreach ($invoice->getPayments() as $p) {
            $last = $last === null || $p->date > $last ? $p->date : $last;
        }
        foreach ($invoice->getCreditNotes() as $n) {
            if (!$n->isDraft() && $n->date !== null && ($last === null || $n->date > $last)) {
                $last = $n->date;
            }
        }
        $invoice->paidAt = $last ?? new \DateTimeImmutable('today');
    }
}
