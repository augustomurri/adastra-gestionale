<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Enum\CustomerType;

/**
 * Costruisce il file XML FatturaPA (formato 1.2, FPR12 per i privati e FPA12 per la pubblica amministrazione)
 * e lo controlla con lo schema ufficiale dell'Agenzia delle Entrate.
 */
class FatturaPaXmlBuilder
{
    private const NS = 'http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2';

    public function __construct(
        private CompanyProvider $companyProvider,
        private TotalsCalculator $totals,
        private Sdi\SdiTransportInterface $transport,
        private string $schemaPath,
    ) {
    }

    /** Nome del file da trasmettere: IT + partita IVA + progressivo di 5 caratteri, diverso a ogni invio. */
    public function fileName(Invoice $invoice): string
    {
        return sprintf('IT%s_%s.xml', $this->companyProvider->get()->vatNumber, $this->progressive($invoice));
    }

    public function build(Invoice $invoice): string
    {
        $company = $this->companyProvider->get();
        $to = $invoice->billTo();
        $totals = $this->totals->compute($invoice);
        $isPa = ($to['type'] ?? '') === CustomerType::PublicAdministration->value;
        $foreign = ($to['country'] ?? 'IT') !== 'IT';
        $format = $isPa ? 'FPA12' : 'FPR12';

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NS, 'p:FatturaElettronica');
        $root->setAttribute('versione', $format);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ds', 'http://www.w3.org/2000/09/xmldsig#');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $doc->appendChild($root);

        // --- Header
        $header = $this->el($root, 'FatturaElettronicaHeader');

        $tx = $this->el($header, 'DatiTrasmissione');
        $id = $this->el($tx, 'IdTrasmittente');
        $this->el($id, 'IdPaese', 'IT');
        $this->el($id, 'IdCodice', $this->transport->transmitterTaxCode() ?? ($company->taxCode ?: $company->vatNumber));
        $this->el($tx, 'ProgressivoInvio', $this->progressive($invoice));
        $this->el($tx, 'FormatoTrasmissione', $format);
        $sdiCode = $to['sdiCode'] ?? null;
        $this->el($tx, 'CodiceDestinatario', $sdiCode ?: ($foreign ? 'XXXXXXX' : '0000000'));
        if (!$sdiCode && !$foreign && !$isPa && !empty($to['pec'])) {
            $this->el($tx, 'PECDestinatario', $to['pec']);
        }

        $seller = $this->el($header, 'CedentePrestatore');
        $sa = $this->el($seller, 'DatiAnagrafici');
        $vat = $this->el($sa, 'IdFiscaleIVA');
        $this->el($vat, 'IdPaese', 'IT');
        $this->el($vat, 'IdCodice', $company->vatNumber);
        $this->el($sa, 'CodiceFiscale', $company->taxCode);
        $this->el($this->el($sa, 'Anagrafica'), 'Denominazione', $this->text($company->name, 80));
        $this->el($sa, 'RegimeFiscale', $company->taxRegime);
        $seat = $this->el($seller, 'Sede');
        $this->el($seat, 'Indirizzo', $this->text($company->address, 60));
        $this->el($seat, 'CAP', $company->postalCode);
        $this->el($seat, 'Comune', $this->text($company->city, 60));
        $this->el($seat, 'Provincia', $company->province);
        $this->el($seat, 'Nazione', 'IT');
        if ($company->reaOffice && $company->reaNumber) {
            $rea = $this->el($seller, 'IscrizioneREA');
            $this->el($rea, 'Ufficio', $company->reaOffice);
            $this->el($rea, 'NumeroREA', $this->text($company->reaNumber, 20));
            if ($company->shareCapital !== null) {
                $this->el($rea, 'CapitaleSociale', $this->amount($company->shareCapital));
                $this->el($rea, 'SocioUnico', $company->singleShareholder ? 'SU' : 'SM');
            }
            $this->el($rea, 'StatoLiquidazione', 'LN');
        }
        if ($company->phone || $company->email) {
            $contacts = $this->el($seller, 'Contatti');
            if ($phone = preg_replace('/[^\d+]/', '', (string) $company->phone)) {
                $this->el($contacts, 'Telefono', substr($phone, 0, 12));
            }
            if ($company->email) {
                $this->el($contacts, 'Email', $company->email);
            }
        }

        $buyer = $this->el($header, 'CessionarioCommittente');
        $ba = $this->el($buyer, 'DatiAnagrafici');
        if (!empty($to['vatNumber'])) {
            $bv = $this->el($ba, 'IdFiscaleIVA');
            $this->el($bv, 'IdPaese', $to['country'] ?? 'IT');
            $this->el($bv, 'IdCodice', $to['vatNumber']);
        }
        if (!empty($to['taxCode']) && !$foreign) {
            $this->el($ba, 'CodiceFiscale', $to['taxCode']);
        }
        $this->el($this->el($ba, 'Anagrafica'), 'Denominazione', $this->text($to['name'] ?? '', 80));
        $bs = $this->el($buyer, 'Sede');
        $this->el($bs, 'Indirizzo', $this->text($to['address'] ?? '', 60));
        $this->el($bs, 'CAP', $foreign ? '00000' : (string) ($to['postalCode'] ?? ''));
        $this->el($bs, 'Comune', $this->text($to['city'] ?? '', 60));
        if (!$foreign && !empty($to['province'])) {
            $this->el($bs, 'Provincia', $to['province']);
        }
        $this->el($bs, 'Nazione', $to['country'] ?? 'IT');

        // --- Body
        $body = $this->el($root, 'FatturaElettronicaBody');
        $general = $this->el($body, 'DatiGenerali');
        $gd = $this->el($general, 'DatiGeneraliDocumento');
        $this->el($gd, 'TipoDocumento', $invoice->type->value);
        $this->el($gd, 'Divisa', 'EUR');
        $this->el($gd, 'Data', $invoice->date->format('Y-m-d'));
        $this->el($gd, 'Numero', $invoice->label());
        if ($totals->stampDuty) {
            $stamp = $this->el($gd, 'DatiBollo');
            $this->el($stamp, 'BolloVirtuale', 'SI');
            $this->el($stamp, 'ImportoBollo', '2.00');
        }
        $this->el($gd, 'ImportoTotaleDocumento', $this->amount($totals->gross));
        foreach ($this->chunks(trim(($invoice->subject ?? '')."\n".($invoice->notes ?? '')), 200) as $chunk) {
            $this->el($gd, 'Causale', $chunk);
        }

        if ($invoice->orderNumber || $invoice->cig || $invoice->cup) {
            $order = $this->el($general, 'DatiOrdineAcquisto');
            $this->el($order, 'IdDocumento', $this->text($invoice->orderNumber ?: '0', 20));
            if ($invoice->orderDate) {
                $this->el($order, 'Data', $invoice->orderDate->format('Y-m-d'));
            }
            if ($invoice->cup) {
                $this->el($order, 'CodiceCUP', $this->text($invoice->cup, 15));
            }
            if ($invoice->cig) {
                $this->el($order, 'CodiceCIG', $this->text($invoice->cig, 15));
            }
        }
        if ($invoice->relatedInvoice?->number !== null) {
            $related = $this->el($general, 'DatiFattureCollegate');
            $this->el($related, 'IdDocumento', $invoice->relatedInvoice->label());
            $this->el($related, 'Data', $invoice->relatedInvoice->date->format('Y-m-d'));
        }

        $goods = $this->el($body, 'DatiBeniServizi');
        $n = 0;
        foreach ($invoice->getLines() as $line) {
            $l = $this->el($goods, 'DettaglioLinee');
            $this->el($l, 'NumeroLinea', (string) ++$n);
            $this->el($l, 'Descrizione', $this->text($line->description, 1000));
            $this->el($l, 'Quantita', number_format((float) $line->quantity, 3, '.', ''));
            if ($line->unit) {
                $this->el($l, 'UnitaMisura', $this->text($line->unit, 10));
            }
            $this->el($l, 'PrezzoUnitario', number_format((float) $line->unitPrice, 4, '.', ''));
            if (bccomp($line->discount, '0', 2) > 0) {
                $sc = $this->el($l, 'ScontoMaggiorazione');
                $this->el($sc, 'Tipo', 'SC');
                $this->el($sc, 'Percentuale', $this->amount($line->discount));
            }
            $this->el($l, 'PrezzoTotale', $this->amount($line->net()));
            $this->el($l, 'AliquotaIVA', $this->amount($line->vatRate));
            if ($line->nature) {
                $this->el($l, 'Natura', $line->nature->value);
            }
        }
        foreach ($totals->summary as $row) {
            $r = $this->el($goods, 'DatiRiepilogo');
            $this->el($r, 'AliquotaIVA', $this->amount($row['rate']));
            if ($row['nature']) {
                $this->el($r, 'Natura', $row['nature']->value);
            }
            $this->el($r, 'ImponibileImporto', $this->amount($row['taxable']));
            $this->el($r, 'Imposta', $this->amount($row['vat']));
            if ($row['nature']) {
                $this->el($r, 'RiferimentoNormativo', $this->text($row['nature']->legalReference(), 100));
            } else {
                $this->el($r, 'EsigibilitaIVA', $invoice->splitPayment ? 'S' : 'I');
            }
        }

        if (!$invoice->isCreditNote()) {
            $pay = $this->el($body, 'DatiPagamento');
            $this->el($pay, 'CondizioniPagamento', 'TP02');
            $pd = $this->el($pay, 'DettaglioPagamento');
            $this->el($pd, 'ModalitaPagamento', $invoice->paymentMethod->value);
            if ($invoice->dueDate) {
                $this->el($pd, 'DataScadenzaPagamento', $invoice->dueDate->format('Y-m-d'));
            }
            $this->el($pd, 'ImportoPagamento', $this->amount($totals->due));
            if ($invoice->paymentMethod->value === 'MP05' && $company->iban) {
                if ($company->bankName) {
                    $this->el($pd, 'IstitutoFinanziario', $this->text($company->bankName, 200));
                }
                $this->el($pd, 'IBAN', strtoupper(str_replace(' ', '', $company->iban)));
            }
        }

        return $doc->saveXML();
    }

    /**
     * Controlla il file con lo schema XSD ufficiale.
     *
     * @return string[] errori; vuoto se il file è valido
     */
    public function validate(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $doc = new \DOMDocument();
        $errors = [];
        if (!$doc->loadXML($xml) || !$doc->schemaValidate($this->schemaPath)) {
            foreach (libxml_get_errors() as $e) {
                $errors[] = trim($e->message);
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_values(array_unique($errors));
    }

    private function progressive(Invoice $invoice): string
    {
        $n = ((int) $invoice->getId()) * 20 + ($invoice->sdiAttempts % 20);

        return strtoupper(str_pad(base_convert((string) $n, 10, 36), 5, '0', STR_PAD_LEFT));
    }

    private function el(\DOMElement $parent, string $name, ?string $value = null): \DOMElement
    {
        $el = $parent->ownerDocument->createElement($name);
        if ($value !== null) {
            $el->appendChild($parent->ownerDocument->createTextNode($value));
        }
        $parent->appendChild($el);

        return $el;
    }

    private function amount(string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** FatturaPA accetta solo caratteri Latin-1: i simboli fuori da quell'insieme vengono traslitterati. */
    private function text(string $value, int $max): string
    {
        $value = strtr($value, ['€' => 'EUR', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...', "\u{00A0}" => ' ']);
        $value = preg_replace('/\s+/u', ' ', trim($value));
        $latin = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $value);
        $value = $latin === false ? preg_replace('/[^\x20-\x7E]/', '', $value) : mb_convert_encoding($latin, 'UTF-8', 'ISO-8859-1');

        return mb_substr($value, 0, $max);
    }

    /** @return string[] */
    private function chunks(string $value, int $size): array
    {
        $value = $this->text($value, 2000);

        return $value === '' ? [] : mb_str_split($value, $size);
    }
}
