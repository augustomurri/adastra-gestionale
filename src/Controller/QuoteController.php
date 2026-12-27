<?php

namespace App\Controller;

use App\Entity\Counter;
use App\Entity\Customer;
use App\Entity\Quote;
use App\Enum\QuoteStatus;
use App\Enum\VatNature;
use App\Repository\CustomerRepository;
use App\Repository\QuoteRepository;
use App\Service\CompanyProvider;
use App\Service\DocumentFormHandler;
use App\Service\Numbering;
use App\Service\PdfRenderer;
use App\Service\TotalsCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/preventivi')]
class QuoteController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private CompanyProvider $companyProvider,
        private TotalsCalculator $totals,
    ) {
    }

    #[Route('', name: 'app_quotes')]
    public function index(Request $request, QuoteRepository $repo): Response
    {
        $q = trim((string) $request->query->get('q'));
        $status = QuoteStatus::tryFrom((string) $request->query->get('stato'));
        $year = $request->query->getInt('anno') ?: null;

        $qb = $repo->createQueryBuilder('d')->join('d.customer', 'c')->addSelect('c')
            ->orderBy('d.year', 'DESC')->addOrderBy('d.number', 'DESC');
        if ($q !== '') {
            $qb->andWhere('c.name LIKE :q OR d.subject LIKE :q OR d.number = :n')
                ->setParameter('q', '%'.addcslashes($q, '%_').'%')->setParameter('n', (int) $q);
        }
        if ($status) {
            $qb->andWhere('d.status = :s')->setParameter('s', $status);
        }
        if ($year) {
            $qb->andWhere('d.year = :y')->setParameter('y', $year);
        }

        return $this->render('quote/index.html.twig', [
            'quotes' => $qb->setMaxResults(500)->getQuery()->getResult(),
            'q' => $q, 'status' => $status, 'year' => $year,
            'years' => array_column($repo->createQueryBuilder('d')->select('DISTINCT d.year')->orderBy('d.year', 'DESC')->getQuery()->getScalarResult(), 'year'),
        ]);
    }

    #[Route('/nuovo', name: 'app_quote_new')]
    public function new(Request $request, DocumentFormHandler $handler, Numbering $numbering, CustomerRepository $customers): Response
    {
        $company = $this->companyProvider->get();
        $quote = new Quote();
        $quote->validUntil = $quote->date->modify('+'.$company->quoteValidityDays.' days');
        $quote->terms = $company->quoteTerms;
        if ($id = $request->query->getInt('cliente')) {
            $quote->customer = $this->em->find(Customer::class, $id);
        }

        return $this->form($quote, $request, $handler, $numbering, $customers);
    }

    #[Route('/{id<\d+>}', name: 'app_quote_show')]
    public function show(Quote $quote): Response
    {
        return $this->render('quote/show.html.twig', ['quote' => $quote, 'totals' => $this->totals->compute($quote)]);
    }

    #[Route('/{id<\d+>}/modifica', name: 'app_quote_edit')]
    public function edit(Quote $quote, Request $request, DocumentFormHandler $handler, Numbering $numbering, CustomerRepository $customers): Response
    {
        return $this->form($quote, $request, $handler, $numbering, $customers);
    }

    #[Route('/{id<\d+>}/pdf', name: 'app_quote_pdf')]
    public function pdf(Quote $quote, Request $request, PdfRenderer $pdf): Response
    {
        $name = sprintf('Preventivo_%d_%d.pdf', $quote->number, $quote->year);

        return new Response($pdf->render($quote), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($request->query->has('download') ? 'attachment' : 'inline', $name),
        ]);
    }

    #[Route('/{id<\d+>}/stato', name: 'app_quote_status', methods: ['POST'])]
    public function status(Quote $quote, Request $request): Response
    {
        $this->checkToken($request);
        if ($status = QuoteStatus::tryFrom($request->request->getString('status'))) {
            $quote->status = $status;
            $this->em->flush();
            $this->addFlash('success', 'Preventivo segnato come «'.mb_strtolower($status->label()).'».');
        }

        return $this->redirectToRoute('app_quote_show', ['id' => $quote->getId()]);
    }

    #[Route('/{id<\d+>}/duplica', name: 'app_quote_duplicate', methods: ['POST'])]
    public function duplicate(Quote $quote, Request $request, Numbering $numbering): Response
    {
        $this->checkToken($request);
        $company = $this->companyProvider->get();
        $copy = new Quote();
        $copy->customer = $quote->customer;
        $copy->subject = $quote->subject;
        $copy->notes = $quote->notes;
        $copy->terms = $quote->terms;
        $copy->validUntil = $copy->date->modify('+'.$company->quoteValidityDays.' days');
        foreach ($quote->getLines() as $line) {
            $copy->getLines()->add($copy->newLine()->copyFrom($line));
        }
        $this->totals->apply($copy);
        $this->em->wrapInTransaction(function () use ($copy, $numbering): void {
            $copy->number = $numbering->next(Counter::QUOTE, $copy->year);
            $this->em->persist($copy);
        });
        $this->addFlash('success', 'Preventivo duplicato: questo è il nuovo n. '.$copy->label().'.');

        return $this->redirectToRoute('app_quote_edit', ['id' => $copy->getId()]);
    }

    #[Route('/{id<\d+>}/elimina', name: 'app_quote_delete', methods: ['POST'])]
    public function delete(Quote $quote, Request $request): Response
    {
        $this->checkToken($request);
        if (!$quote->getInvoices()->isEmpty()) {
            $this->addFlash('error', 'Il preventivo ha fatture collegate: non si può eliminare.');

            return $this->redirectToRoute('app_quote_show', ['id' => $quote->getId()]);
        }
        $this->em->remove($quote);
        $this->em->flush();
        $this->addFlash('success', 'Preventivo eliminato.');

        return $this->redirectToRoute('app_quotes');
    }

    private function form(Quote $quote, Request $request, DocumentFormHandler $handler, Numbering $numbering, CustomerRepository $customers): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $errors = $handler->handle($quote, $request->request->all());
            if (!$errors) {
                $this->em->wrapInTransaction(function () use ($quote, $numbering): void {
                    $quote->number ??= $numbering->next(Counter::QUOTE, $quote->year);
                    $this->em->persist($quote);
                });
                $this->addFlash('success', 'Preventivo n. '.$quote->label().' salvato.');

                return $this->redirectToRoute('app_quote_show', ['id' => $quote->getId()]);
            }
        }

        return $this->render('quote/form.html.twig', [
            'doc' => $quote,
            'errors' => $errors,
            'customers' => $customers->findBy([], ['name' => 'ASC']),
            'natures' => VatNature::cases(),
            'services' => $this->em->getRepository(\App\Entity\Service::class)->findBy(['active' => true], ['category' => 'ASC', 'name' => 'ASC']),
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
