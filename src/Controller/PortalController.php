<?php

namespace App\Controller;

use App\Entity\Contract;
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Quote;
use App\Entity\VaultEntry;
use App\Enum\ContractStatus;
use App\Enum\InvoiceStatus;
use App\Enum\QuoteStatus;
use App\Entity\Notification;
use App\Service\ContractFiles;
use App\Service\Notifier;
use App\Service\PdfRenderer;
use App\Service\Vault\VaultGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Area riservata del cliente. Ogni lettura parte dal cliente dell'utente collegato:
 * un documento di un altro cliente risponde "non trovato", come se non esistesse.
 */
#[Route('/area')]
class PortalController extends StaffController
{
    public function __construct(private EntityManagerInterface $em, private Notifier $notifier)
    {
    }

    #[Route('', name: 'portal_home')]
    public function home(): Response
    {
        $invoices = $this->invoices();

        return $this->render('portal/home.html.twig', [
            'customer' => $this->customer(),
            'quotes' => array_slice($this->quotes(), 0, 5),
            'invoices' => array_slice($invoices, 0, 5),
            'contracts' => $this->contracts(),
            'unpaid' => array_filter($invoices, fn (Invoice $i) => !$i->isPaid() && !$i->isCreditNote()),
            'vaultCount' => $this->em->getRepository(VaultEntry::class)->count(['customer' => $this->customer()]),
        ]);
    }

    #[Route('/preventivi', name: 'portal_quotes')]
    public function quoteList(): Response
    {
        return $this->render('portal/quotes.html.twig', ['quotes' => $this->quotes()]);
    }

    #[Route('/preventivi/{id<\d+>}/pdf', name: 'portal_quote_pdf')]
    public function quotePdf(Quote $quote, PdfRenderer $pdf): Response
    {
        if ($quote->customer !== $this->customer() || $quote->status === QuoteStatus::Draft) {
            throw $this->createNotFoundException();
        }

        $this->seen(Notification::QUOTE, sprintf('ha aperto il preventivo %d/%d', $quote->number, $quote->year), $quote->subject ?? null, $this->generateUrl('app_quote_show', ['id' => $quote->getId()]));

        return $this->pdf($pdf->render($quote), sprintf('Preventivo_%d_%d.pdf', $quote->number, $quote->year));
    }

    #[Route('/fatture', name: 'portal_invoices')]
    public function invoiceList(): Response
    {
        return $this->render('portal/invoices.html.twig', ['invoices' => $this->invoices()]);
    }

    #[Route('/fatture/{id<\d+>}/pdf', name: 'portal_invoice_pdf')]
    public function invoicePdf(Invoice $invoice, PdfRenderer $pdf): Response
    {
        if ($invoice->customer !== $this->customer() || $invoice->isDraft()) {
            throw $this->createNotFoundException();
        }

        $this->seen(Notification::INVOICE, sprintf('ha aperto la %s %d/%d', $invoice->isCreditNote() ? 'nota di credito' : 'fattura', $invoice->number, $invoice->year), $invoice->subject ?? null, $this->generateUrl('app_invoice_show', ['id' => $invoice->getId()]));

        return $this->pdf($pdf->render($invoice), sprintf('%s_%d_%d.pdf', $invoice->isCreditNote() ? 'Nota_di_credito' : 'Fattura', $invoice->number, $invoice->year));
    }

    #[Route('/contratti', name: 'portal_contracts')]
    public function contractList(): Response
    {
        return $this->render('portal/contracts.html.twig', ['contracts' => $this->contracts()]);
    }

    #[Route('/contratti/{id<\d+>}/file', name: 'portal_contract_file')]
    public function contractFile(Contract $contract, Request $request, ContractFiles $files): Response
    {
        if ($contract->customer !== $this->customer() || !$contract->isVisibleToCustomer()) {
            throw $this->createNotFoundException();
        }

        $this->seen(Notification::CONTRACT, sprintf('ha aperto il contratto «%s»', $contract->title), null, $this->generateUrl('app_contract_edit', ['id' => $contract->getId()]));

        return $files->response($contract, $request->query->has('download'));
    }

    #[Route('/accessi', name: 'portal_vault')]
    public function vault(): Response
    {
        return $this->render('portal/vault.html.twig', [
            'entries' => $this->em->getRepository(VaultEntry::class)->findBy(['customer' => $this->customer()], ['category' => 'ASC', 'title' => 'ASC']),
            'confirmMinutes' => intdiv(VaultGuard::CONFIRM_TTL, 60),
        ], new Response(null, 200, ['Cache-Control' => 'no-store, private']));
    }

    #[Route('/accessi/{id<\d+>}/mostra', name: 'portal_vault_reveal', methods: ['POST'])]
    public function reveal(VaultEntry $entry, Request $request, VaultGuard $guard): Response
    {
        $this->checkToken($request);
        if ($entry->customer !== $this->customer()) {
            throw $this->createNotFoundException();
        }

        return $guard->reveal($entry, $this->me(), $request);
    }

    #[Route('/password', name: 'portal_password')]
    public function password(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $user = $this->me();
            $new = $request->request->getString('new');
            if (!$hasher->isPasswordValid($user, $request->request->getString('current'))) {
                $errors[] = 'La password attuale non è corretta.';
            } elseif (mb_strlen($new) < 10) {
                $errors[] = 'La nuova password deve avere almeno 10 caratteri.';
            } elseif ($new !== $request->request->getString('repeat')) {
                $errors[] = 'Le due password nuove non coincidono.';
            } else {
                $user->setPassword($hasher->hashPassword($user, $new));
                $this->em->flush();
                $this->seen(Notification::PASSWORD, 'ha cambiato la password della sua area riservata', null, $this->generateUrl('app_customer_show', ['id' => $this->customer()->getId()]));
                $this->addFlash('success', 'Password cambiata.');

                return $this->redirectToRoute('portal_home');
            }
        }

        return $this->render('portal/password.html.twig', ['errors' => $errors], new Response(null, $errors ? 422 : 200));
    }

    /** Avviso al personale: «Mario Rossi ha aperto la fattura 3/2026». */
    private function seen(string $kind, string $what, ?string $detail, string $url): void
    {
        $user = $this->me();
        $customer = $this->customer();
        $this->notifier->push($kind, $user->getName().' '.$what, trim($customer->name.($detail ? ' · '.$detail : '')), $url, $customer, $user->getEmail());
    }

    private function customer(): Customer
    {
        $customer = $this->me()->getCustomer();
        if ($customer === null) {
            throw $this->createAccessDeniedException();
        }

        return $customer;
    }

    /** @return Quote[] solo quelli già inviati: le bozze restano interne */
    private function quotes(): array
    {
        return $this->em->createQuery('SELECT q FROM '.Quote::class.' q WHERE q.customer = :c AND q.status <> :draft ORDER BY q.date DESC, q.number DESC')
            ->setParameters(['c' => $this->customer(), 'draft' => QuoteStatus::Draft])->getResult();
    }

    /** @return Invoice[] solo quelle emesse */
    private function invoices(): array
    {
        return $this->em->getRepository(Invoice::class)->findBy(['customer' => $this->customer(), 'status' => InvoiceStatus::Issued], ['date' => 'DESC', 'number' => 'DESC']);
    }

    /** @return Contract[] solo quelli firmati o conclusi */
    private function contracts(): array
    {
        return $this->em->createQuery('SELECT c FROM '.Contract::class.' c WHERE c.customer = :c AND c.status <> :draft ORDER BY c.signedAt DESC')
            ->setParameters(['c' => $this->customer(), 'draft' => ContractStatus::Draft])->getResult();
    }

    private function pdf(string $content, string $name): Response
    {
        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', $name),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
