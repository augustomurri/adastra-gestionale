<?php

namespace App\Controller;

use App\Entity\Contract;
use App\Entity\Customer;
use App\Entity\Quote;
use App\Enum\ContractStatus;
use App\Service\ContractFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ContractController extends StaffController
{
    public function __construct(private EntityManagerInterface $em, private ContractFiles $files)
    {
    }

    #[Route('/contratti', name: 'app_contracts')]
    public function index(): Response
    {
        return $this->render('contract/index.html.twig', [
            'contracts' => $this->em->createQuery('SELECT c, cu FROM '.Contract::class.' c JOIN c.customer cu ORDER BY c.createdAt DESC')->getResult(),
        ]);
    }

    #[Route('/clienti/{id<\d+>}/contratti/nuovo', name: 'app_contract_new')]
    public function new(Customer $customer, Request $request): Response
    {
        return $this->form(new Contract($customer), $request);
    }

    #[Route('/contratti/{id<\d+>}', name: 'app_contract_edit')]
    public function edit(Contract $contract, Request $request): Response
    {
        return $this->form($contract, $request);
    }

    #[Route('/contratti/{id<\d+>}/file', name: 'app_contract_file')]
    public function download(Contract $contract, Request $request): Response
    {
        return $this->files->response($contract, $request->query->has('download'));
    }

    #[Route('/contratti/{id<\d+>}/elimina', name: 'app_contract_delete', methods: ['POST'])]
    public function delete(Contract $contract, Request $request): Response
    {
        $this->checkToken($request);
        $customerId = $contract->customer->getId();
        $this->files->remove($contract);
        $this->em->remove($contract);
        $this->em->flush();
        $this->addFlash('success', 'Contratto eliminato.');

        return $this->redirectToRoute('app_customer_show', ['id' => $customerId]);
    }

    private function form(Contract $contract, Request $request): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $contract->title = (string) self::text($request, 'title', 200);
            $contract->reference = self::text($request, 'reference', 60);
            $contract->status = ContractStatus::tryFrom($request->request->getString('status')) ?? ContractStatus::Draft;
            $contract->signedAt = self::date($request, 'signedAt');
            $contract->startDate = self::date($request, 'startDate');
            $contract->endDate = self::date($request, 'endDate');
            $contract->notes = self::text($request, 'notes', 5000);
            $quoteId = $request->request->getInt('quote');
            $quote = $quoteId ? $this->em->getRepository(Quote::class)->find($quoteId) : null;
            $contract->quote = $quote && $quote->customer === $contract->customer ? $quote : null;

            if ($contract->title === '') {
                $errors[] = 'Indica il titolo del contratto.';
            }
            if ($contract->startDate && $contract->endDate && $contract->endDate < $contract->startDate) {
                $errors[] = 'La scadenza non può venire prima della data di inizio.';
            }
            if ($contract->status !== ContractStatus::Draft && !$contract->signedAt) {
                $errors[] = 'Indica la data della firma.';
            }
            $file = $request->files->get('file');
            if (!$errors && $file instanceof UploadedFile && ($error = $this->files->attach($contract, $file))) {
                $errors[] = $error;
            }
            if (!$errors) {
                if ($request->request->getBoolean('removeFile') && !$file) {
                    $this->files->remove($contract);
                }
                $this->em->persist($contract);
                $this->em->flush();
                $this->addFlash('success', 'Contratto salvato.');

                return $this->redirectToRoute('app_customer_show', ['id' => $contract->customer->getId()]);
            }
        }

        return $this->render('contract/form.html.twig', [
            'contract' => $contract,
            'errors' => $errors,
            'statuses' => ContractStatus::cases(),
            'quotes' => $this->em->getRepository(Quote::class)->findBy(['customer' => $contract->customer], ['date' => 'DESC']),
        ], new Response(null, $errors ? 422 : 200));
    }
}
