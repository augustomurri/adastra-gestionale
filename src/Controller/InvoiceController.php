<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Entity\Quote;
use App\Enum\DocumentType;
use App\Enum\InvoiceStatus;
use App\Enum\PaymentMethod;
use App\Enum\SdiStatus;
use App\Enum\VatNature;
use App\Repository\CustomerRepository;
use App\Repository\InvoiceRepository;
use App\Service\CompanyProvider;
use App\Service\DocumentFormHandler;
use App\Service\FatturaPaXmlBuilder;
use App\Service\InvoiceWorkflow;
use App\Service\Payments;
use App\Service\PdfRenderer;
use App\Service\Sdi\SdiTransportInterface;
use App\Service\TotalsCalculator;
use App\Util\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/fatture')]
class InvoiceController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private InvoiceWorkflow $workflow,
        private CompanyProvider $companyProvider,
        private TotalsCalculator $totals,
        private SdiTransportInterface $transport,
    ) {
    }

    #[Route('/note-di-credito', name: 'app_credit_notes')]
    public function creditNotes(Request $request, InvoiceRepository $repo): Response
    {
        return $this->index($request, $repo, DocumentType::CreditNote);
    }

    #[Route('', name: 'app_invoices')]
    public function index(Request $request, InvoiceRepository $repo, DocumentType $type = DocumentType::Invoice): Response
    {
        $q = trim((string) $request->query->get('q'));
        $filter = (string) $request->query->get('filtro');
        $year = $request->query->getInt('anno') ?: null;

        // Le bozze (senza numero) in cima, poi dalla più recente
        $qb = $repo->createQueryBuilder('d')->join('d.customer', 'c')->addSelect('c')
            ->addSelect('CASE WHEN d.number IS NULL THEN 1 ELSE 0 END AS HIDDEN isDraft')
            ->orderBy('isDraft', 'DESC')->addOrderBy('d.year', 'DESC')->addOrderBy('d.number', 'DESC')->addOrderBy('d.id', 'DESC')
            ->andWhere('d.type = :type')->setParameter('type', $type);
        if ($q !== '') {
            $qb->andWhere('c.name LIKE :q OR d.subject LIKE :q OR d.number = :n OR d.cig LIKE :q')
                ->setParameter('q', '%'.addcslashes($q, '%_').'%')->setParameter('n', (int) $q);
        }
        if ($year) {
            $qb->andWhere('d.year = :y')->setParameter('y', $year);
        }
        match ($filter) {
            'bozze' => $qb->andWhere('d.status = :st')->setParameter('st', InvoiceStatus::Draft),
            'da-incassare' => $qb->andWhere('d.status = :st AND d.paidAt IS NULL AND d.type = :t')
                ->setParameter('st', InvoiceStatus::Issued)->setParameter('t', DocumentType::Invoice),
            'scadute' => $qb->andWhere('d.status = :st AND d.paidAt IS NULL AND d.type = :t AND d.dueDate < :today')
                ->setParameter('st', InvoiceStatus::Issued)->setParameter('t', DocumentType::Invoice)->setParameter('today', new \DateTimeImmutable('today')),
            'pagate' => $qb->andWhere('d.paidAt IS NOT NULL'),
            'parziali' => $qb->andWhere('d.status = :st AND d.paidAt IS NULL AND d.settledAmount > 0')->setParameter('st', InvoiceStatus::Issued),
            'da-inviare' => $qb->andWhere('d.status = :st AND d.sdiStatus IN (:sdi)')
                ->setParameter('st', InvoiceStatus::Issued)->setParameter('sdi', [SdiStatus::None, SdiStatus::Rejected, SdiStatus::Error]),
            default => null,
        };
        $invoices = $qb->setMaxResults(500)->getQuery()->getResult();

        $net = $due = '0.00';
        foreach ($invoices as $i) {
            if (!$i->isDraft()) {
                $sign = $i->isCreditNote() ? '-1' : '1';
                $net = bcadd($net, bcmul($i->netTotal, $sign, 2), 2);
                if (!$i->isPaid() && !$i->isCreditNote()) {
                    $due = bcadd($due, $i->residual(), 2);
                }
            }
        }

        return $this->render($type === DocumentType::CreditNote ? 'invoice/credit_notes.html.twig' : 'invoice/index.html.twig', [
            'invoices' => $invoices, 'q' => $q, 'filter' => $filter, 'year' => $year, 'net' => $net, 'due' => $due,
            'years' => array_column($repo->createQueryBuilder('d')->select('DISTINCT d.year')->where('d.type = :type')->setParameter('type', $type)->orderBy('d.year', 'DESC')->getQuery()->getScalarResult(), 'year'),
        ]);
    }

    #[Route('/nuova', name: 'app_invoice_new')]
    public function new(Request $request, DocumentFormHandler $handler, CustomerRepository $customers): Response
    {
        $quote = ($id = $request->query->getInt('preventivo')) ? $this->em->find(Quote::class, $id) : null;
        $invoice = $this->workflow->draft($quote);
        if ($quote === null && ($id = $request->query->getInt('cliente')) && ($customer = $this->em->find(Customer::class, $id))) {
            $invoice->customer = $customer;
            $invoice->splitPayment = $customer->splitPayment;
            $days = $customer->paymentDays ?? $this->companyProvider->get()->defaultPaymentDays;
            $invoice->dueDate = $invoice->date->modify("+$days days");
        }

        return $this->form($invoice, $request, $handler, $customers);
    }

    #[Route('/{id<\d+>}', name: 'app_invoice_show')]
    public function show(Invoice $invoice): Response
    {
        return $this->render('invoice/show.html.twig', [
            'invoice' => $invoice,
            'totals' => $this->totals->compute($invoice),
            'problems' => $invoice->isDraft() ? $this->workflow->problems($invoice) : [],
            'sdiConfigured' => $this->transport->isConfigured(),
            'sdiProvider' => $this->transport->name(),
            'creditNotes' => $invoice->getCreditNotes(),
            'methods' => PaymentMethod::cases(),
        ]);
    }

    #[Route('/{id<\d+>}/modifica', name: 'app_invoice_edit')]
    public function edit(Invoice $invoice, Request $request, DocumentFormHandler $handler, CustomerRepository $customers): Response
    {
        if (!$invoice->isEditable()) {
            $this->addFlash('error', 'Una fattura emessa non si modifica: per correggerla emetti una nota di credito.');

            return $this->redirectToRoute('app_invoice_show', ['id' => $invoice->getId()]);
        }

        return $this->form($invoice, $request, $handler, $customers);
    }

    #[Route('/{id<\d+>}/emetti', name: 'app_invoice_issue', methods: ['POST'])]
    public function issue(Invoice $invoice, Request $request): Response
    {
        $this->checkToken($request);
        $id = $invoice->getId();
        try {
            $this->workflow->issue($invoice);
            $this->addFlash('success', sprintf('%s n. %s emessa.', $invoice->type->label(), $invoice->label()));
        } catch (\DomainException|\LogicException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_invoice_show', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/pdf', name: 'app_invoice_pdf')]
    public function pdf(Invoice $invoice, Request $request, PdfRenderer $pdf): Response
    {
        $name = $invoice->isDraft()
            ? 'Fattura_bozza.pdf'
            : sprintf('%s_%d_%d.pdf', $invoice->isCreditNote() ? 'Nota_di_credito' : 'Fattura', $invoice->number, $invoice->year);

        return new Response($pdf->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($request->query->has('download') ? 'attachment' : 'inline', $name),
        ]);
    }

    #[Route('/{id<\d+>}/xml', name: 'app_invoice_xml')]
    public function xml(Invoice $invoice, FatturaPaXmlBuilder $builder): Response
    {
        if ($invoice->isDraft()) {
            throw $this->createNotFoundException('Il file XML esiste solo per le fatture emesse.');
        }

        return new Response($builder->build($invoice), 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $invoice->sdiFileName ?? $builder->fileName($invoice)),
        ]);
    }

    #[Route('/{id<\d+>}/invia', name: 'app_invoice_send', methods: ['POST'])]
    public function send(Invoice $invoice, Request $request): Response
    {
        $this->checkToken($request);
        try {
            $this->workflow->sendToSdi($invoice);
            $this->addFlash('success', 'Fattura inviata a SDI. L\'esito arriva di solito entro pochi minuti.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_invoice_show', ['id' => $invoice->getId()]);
    }

    #[Route('/{id<\d+>}/esito', name: 'app_invoice_sdi_refresh', methods: ['POST'])]
    public function sdiRefresh(Invoice $invoice, Request $request): Response
    {
        $this->checkToken($request);
        if ($status = SdiStatus::tryFrom($request->request->getString('status'))) {
            // Esito registrato a mano
            $this->workflow->markSdi($invoice, $status);
            $this->addFlash('success', 'Stato SDI aggiornato: '.mb_strtolower($status->label()).'.');
        } else {
            try {
                $changed = $this->workflow->refreshSdiStatus($invoice);
                $this->addFlash('success', $changed ? 'Nuovo esito: '.mb_strtolower($invoice->sdiStatus->label()).'.' : 'Nessuna novità da SDI.');
            } catch (\Throwable $e) {
                $this->addFlash('error', 'Non riesco a leggere l\'esito: '.$e->getMessage());
            }
        }

        return $this->redirectToRoute('app_invoice_show', ['id' => $invoice->getId()]);
    }

    #[Route('/{id<\d+>}/pagamento', name: 'app_invoice_payment', methods: ['POST'])]
    public function payment(Invoice $invoice, Request $request, Payments $payments): Response
    {
        $this->checkToken($request);
        $r = $request->request;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $r->getString('date'));
        try {
            if (!$date) {
                throw new \DomainException('Indica la data del pagamento.');
            }
            $payment = $payments->register(
                $invoice, Money::parse($r->getString('amount'), 2), $date,
                PaymentMethod::tryFrom($r->getString('method')) ?? $invoice->paymentMethod,
                mb_substr(trim($r->getString('transactionId')), 0, 100) ?: null, trim($r->getString('notes')) ?: null, $this->getUser()?->getName(),
            );
            $this->addFlash('success', sprintf('Pagamento di %s € registrato. %s', number_format((float) $payment->amount, 2, ',', '.'),
                $invoice->isPaid() ? 'La fattura è saldata.' : 'Restano da incassare '.number_format((float) $invoice->residual(), 2, ',', '.').' €.'));
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_invoice_show', ['id' => $invoice->getId()]);
    }

    #[Route('/pagamenti/{id<\d+>}/elimina', name: 'app_payment_delete', methods: ['POST'])]
    public function paymentDelete(Payment $payment, Request $request, Payments $payments): Response
    {
        $this->checkToken($request);
        $id = $payment->invoice->getId();
        $payments->remove($payment);
        $this->addFlash('success', 'Pagamento eliminato.');

        return $this->redirectToRoute('app_invoice_show', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/nota-di-credito', name: 'app_invoice_credit_note', methods: ['POST'])]
    public function creditNote(Invoice $invoice, Request $request): Response
    {
        $this->checkToken($request);
        if ($invoice->isDraft() || $invoice->isCreditNote()) {
            throw $this->createNotFoundException();
        }
        $note = $this->workflow->creditNote($invoice);
        $this->em->persist($note);
        $this->em->flush();
        $this->addFlash('success', 'Bozza di nota di credito creata: controlla le righe (per uno storno parziale togli quelle che restano valide) ed emettila.');

        return $this->redirectToRoute('app_invoice_edit', ['id' => $note->getId()]);
    }

    #[Route('/{id<\d+>}/elimina', name: 'app_invoice_delete', methods: ['POST'])]
    public function delete(Invoice $invoice, Request $request): Response
    {
        $this->checkToken($request);
        if (!$invoice->isDraft()) {
            $this->addFlash('error', 'Solo le bozze si possono eliminare.');

            return $this->redirectToRoute('app_invoice_show', ['id' => $invoice->getId()]);
        }
        $this->em->remove($invoice);
        $this->em->flush();
        $this->addFlash('success', 'Bozza eliminata.');

        return $this->redirectToRoute('app_invoices');
    }

    private function form(Invoice $invoice, Request $request, DocumentFormHandler $handler, CustomerRepository $customers): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $errors = $handler->handle($invoice, $request->request->all());
            if (!$errors) {
                $this->workflow->refreshAfterEdit($invoice);
                $this->em->persist($invoice);
                $this->em->flush();
                $this->addFlash('success', $invoice->isDraft() ? 'Bozza salvata.' : 'Fattura n. '.$invoice->label().' corretta: ora puoi inviarla di nuovo.');

                return $this->redirectToRoute('app_invoice_show', ['id' => $invoice->getId()]);
            }
        }

        return $this->render('invoice/form.html.twig', [
            'doc' => $invoice,
            'errors' => $errors,
            'customers' => $customers->findBy([], ['name' => 'ASC']),
            'natures' => VatNature::cases(),
            'services' => $this->em->getRepository(\App\Entity\Service::class)->findBy(['active' => true], ['category' => 'ASC', 'name' => 'ASC']),
            'paymentMethods' => PaymentMethod::cases(),
            'company' => $this->companyProvider->get(),
        ], new Response(null, $errors ? 422 : 200));
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('action', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Sessione scaduta: ricarica la pagina.');
        }
    }
}
