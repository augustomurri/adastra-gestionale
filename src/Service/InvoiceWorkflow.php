<?php

namespace App\Service;

use App\Entity\Counter;
use App\Entity\Invoice;
use App\Entity\Quote;
use App\Enum\DocumentType;
use App\Enum\InvoiceStatus;
use App\Enum\SdiStatus;
use App\Service\Sdi\SdiException;
use App\Service\Sdi\SdiTransportInterface;
use Doctrine\ORM\EntityManagerInterface;

/** Passaggi di stato di una fattura: creazione da preventivo, emissione, invio a SDI, aggiornamento degli esiti. */
class InvoiceWorkflow
{
    public function __construct(
        private EntityManagerInterface $em,
        private Numbering $numbering,
        private TotalsCalculator $totals,
        private CompanyProvider $companyProvider,
        private FatturaPaXmlBuilder $xmlBuilder,
        private SdiTransportInterface $transport,
        private Payments $payments,
    ) {
    }

    /** Bozza con i valori predefiniti dell'azienda e del cliente. */
    public function draft(?Quote $quote = null): Invoice
    {
        $company = $this->companyProvider->get();
        $invoice = new Invoice();
        $invoice->paymentMethod = $company->defaultPaymentMethod;
        $invoice->notes = $company->invoiceNotes;
        if ($quote !== null) {
            $invoice->quote = $quote;
            $invoice->customer = $quote->customer;
            $invoice->subject = $quote->subject;
            $invoice->splitPayment = (bool) $quote->customer?->splitPayment;
            foreach ($quote->getLines() as $line) {
                $invoice->getLines()->add($invoice->newLine()->copyFrom($line));
            }
            $this->totals->apply($invoice);
        }
        $days = $invoice->customer?->paymentDays ?? $company->defaultPaymentDays;
        $invoice->dueDate = $invoice->date->modify("+$days days");

        return $invoice;
    }

    /** Nota di credito a storno totale di una fattura emessa. */
    public function creditNote(Invoice $source): Invoice
    {
        $note = new Invoice();
        $note->type = DocumentType::CreditNote;
        $note->customer = $source->customer;
        $note->relatedInvoice = $source;
        $note->paymentMethod = $source->paymentMethod;
        $note->splitPayment = $source->splitPayment;
        $note->cig = $source->cig;
        $note->cup = $source->cup;
        $note->subject = sprintf('Storno fattura n. %s del %s', $source->label(), $source->date->format('d/m/Y'));
        foreach ($source->getLines() as $line) {
            $note->getLines()->add($note->newLine()->copyFrom($line));
        }
        $this->totals->apply($note);

        return $note;
    }

    /**
     * Cosa impedisce l'emissione.
     *
     * @return string[]
     */
    public function problems(Invoice $invoice): array
    {
        $problems = [];
        if (!$this->companyProvider->get()->isComplete()) {
            $problems[] = 'Completa i dati dell\'azienda nelle impostazioni.';
        }
        if ($missing = $invoice->customer?->invoicingProblems()) {
            $problems[] = 'Nell\'anagrafica del cliente manca: '.implode(', ', $missing).'.';
        }
        if ($invoice->getLines()->isEmpty()) {
            $problems[] = 'La fattura non ha righe.';
        }
        if ($invoice->date > new \DateTimeImmutable('today')) {
            $problems[] = 'La data della fattura è nel futuro.';
        }
        if ($invoice->isDraft()) {
            $last = $this->em->createQuery('SELECT MAX(i.date) FROM '.Invoice::class.' i WHERE i.year = :y AND i.number IS NOT NULL')
                ->setParameter('y', (int) $invoice->date->format('Y'))->getSingleScalarResult();
            if ($last !== null && $invoice->date->format('Y-m-d') < substr((string) $last, 0, 10)) {
                $problems[] = sprintf('Esiste già una fattura con data %s: la numerazione deve seguire l\'ordine delle date.', (new \DateTimeImmutable($last))->format('d/m/Y'));
            }
        }

        return $problems;
    }

    /** Assegna il numero, congela i dati del cliente e rende la fattura definitiva. */
    public function issue(Invoice $invoice): void
    {
        if (!$invoice->isDraft()) {
            throw new \LogicException('La fattura è già stata emessa.');
        }
        if ($problems = $this->problems($invoice)) {
            throw new \DomainException(implode(' ', $problems));
        }

        $this->em->wrapInTransaction(function () use ($invoice): void {
            $invoice->year = (int) $invoice->date->format('Y');
            $invoice->number = $this->numbering->next(Counter::INVOICE, $invoice->year);
            $invoice->customerSnapshot = $invoice->customer->snapshot();
            $invoice->status = InvoiceStatus::Issued;
            $invoice->issuedAt = new \DateTimeImmutable();
            $this->totals->apply($invoice);

            if ($errors = $this->xmlBuilder->validate($this->xmlBuilder->build($invoice))) {
                // L'eccezione annulla la transazione: il numero non viene consumato
                throw new \DomainException('Il file per SDI non è valido: '.implode(' ', array_slice($errors, 0, 3)));
            }
            // Una nota di credito riduce quanto resta da incassare sulla fattura che storna
            if ($invoice->isCreditNote() && ($source = $invoice->relatedInvoice) !== null) {
                if (!$source->getCreditNotes()->contains($invoice)) {
                    $source->getCreditNotes()->add($invoice);
                }
                $this->payments->refresh($source);
            }
        });
    }

    /** Dopo uno scarto di SDI la fattura si corregge e si rimanda con lo stesso numero: qui si aggiornano i dati congelati. */
    public function refreshAfterEdit(Invoice $invoice): void
    {
        if (!$invoice->isDraft()) {
            $invoice->customerSnapshot = $invoice->customer->snapshot();
        }
        $this->totals->apply($invoice);
    }

    public function sendToSdi(Invoice $invoice): void
    {
        if ($invoice->isDraft()) {
            throw new \DomainException('Emetti la fattura prima di inviarla.');
        }
        if (!$invoice->sdiStatus->canResend()) {
            throw new \DomainException('La fattura è già stata inviata a SDI.');
        }

        ++$invoice->sdiAttempts;
        $xml = $this->xmlBuilder->build($invoice);
        if ($errors = $this->xmlBuilder->validate($xml)) {
            throw new \DomainException('Il file per SDI non è valido: '.implode(' ', array_slice($errors, 0, 3)));
        }
        $invoice->sdiFileName = $this->xmlBuilder->fileName($invoice);

        try {
            $invoice->sdiId = $this->transport->send($invoice->sdiFileName, $xml);
            $invoice->sdiStatus = SdiStatus::Sent;
            $invoice->sdiMessage = null;
            $invoice->sdiSentAt = $invoice->sdiUpdatedAt = new \DateTimeImmutable();
        } catch (SdiException $e) {
            $invoice->sdiStatus = SdiStatus::Error;
            $invoice->sdiMessage = $e->getMessage();
            $invoice->sdiUpdatedAt = new \DateTimeImmutable();
            $this->em->flush();
            throw new \DomainException('Invio non riuscito: '.$e->getMessage(), 0, $e);
        }
        $this->em->flush();
    }

    /** Chiede all'intermediario l'esito dell'invio. Ritorna true se lo stato è cambiato. */
    public function refreshSdiStatus(Invoice $invoice): bool
    {
        if ($invoice->sdiId === null || $invoice->sdiStatus->isFinal() && $invoice->sdiStatus !== SdiStatus::Delivered) {
            return false;
        }
        $update = $this->transport->status($invoice->sdiId);
        if ($update === null || ($update->status === $invoice->sdiStatus && $update->message === $invoice->sdiMessage)) {
            return false;
        }
        $invoice->sdiStatus = $update->status;
        $invoice->sdiMessage = $update->message;
        $invoice->sdiUpdatedAt = new \DateTimeImmutable();
        $this->em->flush();

        return true;
    }

    /** Segna a mano l'esito, per chi carica il file sul portale dell'Agenzia senza intermediario. */
    public function markSdi(Invoice $invoice, SdiStatus $status): void
    {
        $invoice->sdiStatus = $status;
        $invoice->sdiMessage = null;
        $invoice->sdiUpdatedAt = new \DateTimeImmutable();
        if ($status === SdiStatus::Sent && $invoice->sdiSentAt === null) {
            $invoice->sdiSentAt = $invoice->sdiUpdatedAt;
        }
        $this->em->flush();
    }
}
