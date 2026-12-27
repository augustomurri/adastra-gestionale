<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Entity\Expense;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Entity\Quote;
use App\Enum\DocumentType;
use App\Enum\InvoiceStatus;
use App\Service\Expense\ExpenseFiles;
use App\Service\FatturaPaXmlBuilder;
use App\Service\PdfRenderer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Esportazione di gruppo: uno ZIP con i documenti di un periodo, da consegnare al commercialista. */
#[Route('/utilita/esporta')]
class ExportController extends StaffController
{
    public const TYPES = [
        'fatture' => ['Fatture emesse', 'PDF di ogni fattura, con elenco riepilogativo'],
        'note' => ['Note di credito', 'PDF di ogni nota di credito emessa, con elenco'],
        'preventivi' => ['Preventivi', 'PDF di ogni preventivo'],
        'spese' => ['Spese', 'Ricevute e fatture caricate, con elenco'],
        'pagamenti' => ['Pagamenti ricevuti', 'Elenco degli incassi del periodo'],
        'clienti' => ['Clienti', 'Anagrafica completa (non dipende dalle date)'],
    ];
    private const MAX_PDF = 400;

    public function __construct(private EntityManagerInterface $em, private PdfRenderer $pdf, private FatturaPaXmlBuilder $xml, private ExpenseFiles $files)
    {
    }

    #[Route('', name: 'app_export')]
    public function index(Request $request): Response
    {
        $from = new \DateTimeImmutable('first day of last month');
        $to = new \DateTimeImmutable('last day of last month');
        $types = ['fatture', 'note', 'spese'];
        $withXml = false;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $types = array_values(array_intersect(array_keys(self::TYPES), (array) $request->request->all('types')));
            $withXml = $request->request->getBoolean('xml');
            $f = self::date($request, 'from');
            $t = self::date($request, 'to');
            [$from, $to] = [$f ?? $from, $t ?? $to];
            $error = match (true) {
                !$types => 'Scegli almeno una cosa da esportare.',
                !$f || !$t => 'Indica le due date.',
                $f > $t => 'La data di inizio viene dopo quella di fine.',
                default => $this->tooMany($types, $from, $to),
            };
            if ($error === null) {
                return $this->zip($types, $from, $to, $withXml);
            }
            $this->addFlash('error', $error);
        }

        return $this->render('export/index.html.twig', ['types' => self::TYPES, 'chosen' => $types, 'from' => $from, 'to' => $to, 'withXml' => $withXml]);
    }

    /** @param string[] $types */
    private function tooMany(array $types, \DateTimeImmutable $from, \DateTimeImmutable $to): ?string
    {
        $n = 0;
        foreach (['fatture' => Invoice::class, 'note' => Invoice::class, 'preventivi' => Quote::class] as $type => $class) {
            if (in_array($type, $types, true)) {
                $n += count($type === 'preventivi' ? $this->quotes($from, $to) : $this->invoices($type === 'note' ? DocumentType::CreditNote : DocumentType::Invoice, $from, $to));
            }
        }

        return $n > self::MAX_PDF ? sprintf('Nel periodo ci sono %d documenti da generare: scegli un periodo più breve (massimo %d per volta).', $n, self::MAX_PDF) : null;
    }

    /** @param string[] $types */
    private function zip(array $types, \DateTimeImmutable $from, \DateTimeImmutable $to, bool $withXml): Response
    {
        set_time_limit(600);
        $tmp = tempnam(sys_get_temp_dir(), 'export');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $n = static fn (?string $v) => str_replace('.', ',', (string) $v);
        $d = static fn (?\DateTimeInterface $v) => $v?->format('d/m/Y');
        $summary = [];

        foreach (['fatture' => [DocumentType::Invoice, 'Fattura'], 'note' => [DocumentType::CreditNote, 'Nota_di_credito']] as $type => [$docType, $prefix]) {
            if (!in_array($type, $types, true)) {
                continue;
            }
            $dir = $type === 'fatture' ? 'fatture' : 'note-di-credito';
            $rows = [['Numero', 'Data', 'Cliente', 'P.IVA / C.F.', 'Imponibile', 'IVA', 'Totale', 'Da pagare', 'Incassato', 'Saldata il', 'Esito SDI', 'File']];
            $list = $this->invoices($docType, $from, $to);
            foreach ($list as $i) {
                $name = sprintf('%s_%d_%04d_%s.pdf', $prefix, $i->year, $i->number, self::slug($i->billTo()['name'] ?? $i->customer->name));
                $zip->addFromString($dir.'/'.$name, $this->pdf->render($i));
                if ($withXml) {
                    $zip->addFromString($dir.'/xml/'.($i->sdiFileName ?? $this->xml->fileName($i)), $this->xml->build($i));
                }
                $bill = $i->billTo();
                $rows[] = [$i->label(), $d($i->date), $bill['name'] ?? $i->customer->name, $bill['vatNumber'] ?? $bill['taxCode'] ?? '', $n($i->netTotal), $n($i->vatTotal), $n($i->grossTotal), $n($i->amountDue),
                    $type === 'fatture' ? $n($i->paidTotal()) : '', $type === 'fatture' ? $d($i->paidAt) : '', $i->sdiStatus->label(), $name];
            }
            $zip->addFromString($dir.'/elenco.csv', self::csv($rows));
            $summary[] = sprintf('%s: %d', self::TYPES[$type][0], count($list));
        }
        if (in_array('preventivi', $types, true)) {
            $rows = [['Numero', 'Data', 'Cliente', 'Oggetto', 'Stato', 'Imponibile', 'Totale', 'File']];
            $list = $this->quotes($from, $to);
            foreach ($list as $q) {
                $name = sprintf('Preventivo_%d_%04d_%s.pdf', $q->year, $q->number, self::slug($q->customer->name));
                $zip->addFromString('preventivi/'.$name, $this->pdf->render($q));
                $rows[] = [$q->label(), $d($q->date), $q->customer->name, $q->subject, $q->status->value, $n($q->netTotal), $n($q->grossTotal), $name];
            }
            $zip->addFromString('preventivi/elenco.csv', self::csv($rows));
            $summary[] = 'Preventivi: '.count($list);
        }
        if (in_array('spese', $types, true)) {
            $rows = [['Data', 'Fornitore', 'Descrizione', 'N. documento', 'Categoria', 'Cliente', 'Imponibile', 'IVA', 'Totale', 'File', 'Note']];
            $list = $this->em->createQuery('SELECT e FROM '.Expense::class.' e WHERE e.date BETWEEN :f AND :t ORDER BY e.date, e.id')->setParameters(['f' => $from, 't' => $to])->getResult();
            foreach ($list as $e) {
                $name = '';
                if ($this->files->exists($e)) {
                    $name = $this->files->exportName($e);
                    $zip->addFile($this->files->path($e), 'spese/'.$name);
                }
                $rows[] = [$d($e->date), $e->supplier, $e->description, $e->documentNumber, $e->category?->name, $e->customer?->name, $n($e->netAmount()), $n($e->vatAmount), $n($e->grossAmount), $name, $e->notes];
            }
            $zip->addFromString('spese/elenco.csv', self::csv($rows));
            $summary[] = 'Spese: '.count($list);
        }
        if (in_array('pagamenti', $types, true)) {
            $rows = [['Data', 'Fattura', 'Cliente', 'Metodo', 'ID transazione', 'Note', 'Importo']];
            $list = $this->em->createQuery('SELECT p, i, c FROM '.Payment::class.' p JOIN p.invoice i JOIN i.customer c WHERE p.date BETWEEN :f AND :t ORDER BY p.date, p.id')->setParameters(['f' => $from, 't' => $to])->getResult();
            foreach ($list as $p) {
                $rows[] = [$d($p->date), $p->invoice->label(), $p->invoice->customer->name, $p->method->label(), $p->transactionId, $p->notes, $n($p->amount)];
            }
            $zip->addFromString('pagamenti.csv', self::csv($rows));
            $summary[] = 'Pagamenti: '.count($list);
        }
        if (in_array('clienti', $types, true)) {
            $rows = [['Nome', 'Tipo', 'P.IVA', 'Codice fiscale', 'Indirizzo', 'CAP', 'Comune', 'Provincia', 'Paese', 'Codice SDI', 'PEC', 'Email', 'Telefono', 'Referente']];
            $list = $this->em->getRepository(Customer::class)->findBy([], ['name' => 'ASC']);
            foreach ($list as $c) {
                $rows[] = [$c->name, $c->type->value, $c->vatNumber, $c->taxCode, $c->address, $c->postalCode, $c->city, $c->province, $c->country, $c->sdiCode, $c->pec, $c->email, $c->phone, $c->contactName];
            }
            $zip->addFromString('clienti.csv', self::csv($rows));
            $summary[] = 'Clienti: '.count($list);
        }
        $zip->addFromString('LEGGIMI.txt', sprintf("Esportazione dal gestionale Adastra\r\nPeriodo: dal %s al %s\r\nGenerata il %s\r\n\r\n%s\r\n\r\nGli elenchi .csv si aprono con Excel (separatore punto e virgola).\r\n",
            $from->format('d/m/Y'), $to->format('d/m/Y'), date('d/m/Y H:i'), implode("\r\n", $summary)));
        $zip->close();

        $response = $this->file($tmp, sprintf('adastra_%s_%s.zip', $from->format('Y-m-d'), $to->format('Y-m-d')));
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /** @return Invoice[] solo documenti emessi, per data del documento */
    private function invoices(DocumentType $type, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->em->createQuery('SELECT i, c FROM '.Invoice::class.' i JOIN i.customer c WHERE i.type = :type AND i.status = :st AND i.date BETWEEN :f AND :t ORDER BY i.year, i.number')
            ->setParameters(['type' => $type, 'st' => InvoiceStatus::Issued, 'f' => $from, 't' => $to])->getResult();
    }

    /** @return Quote[] */
    private function quotes(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->em->createQuery('SELECT q, c FROM '.Quote::class.' q JOIN q.customer c WHERE q.date BETWEEN :f AND :t ORDER BY q.year, q.number')->setParameters(['f' => $from, 't' => $to])->getResult();
    }

    private static function slug(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name;

        return mb_substr(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $ascii), '-'), 0, 40) ?: 'cliente';
    }

    /** @param list<list<mixed>> $rows */
    private static function csv(array $rows): string
    {
        $mem = fopen('php://temp', 'w+');
        fwrite($mem, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($mem, $row, ';', '"', '');
        }
        rewind($mem);

        return (string) stream_get_contents($mem);
    }
}
