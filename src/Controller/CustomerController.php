<?php

namespace App\Controller;

use App\Entity\Contract;
use App\Entity\Customer;
use App\Entity\User;
use App\Entity\VaultEntry;
use App\Service\Vault\VaultGuard;
use App\Entity\Invoice;
use App\Entity\Quote;
use App\Form\CustomerType;
use App\Repository\CustomerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/clienti')]
class CustomerController extends AbstractController
{
    #[Route('', name: 'app_customers')]
    public function index(Request $request, CustomerRepository $repo): Response
    {
        $q = trim((string) $request->query->get('q'));
        $qb = $repo->createQueryBuilder('c')->orderBy('c.name');
        if ($q !== '') {
            $qb->andWhere('c.name LIKE :q OR c.vatNumber LIKE :q OR c.taxCode LIKE :q OR c.city LIKE :q OR c.email LIKE :q')
                ->setParameter('q', '%'.addcslashes($q, '%_').'%');
        }

        return $this->render('customer/index.html.twig', ['customers' => $qb->getQuery()->getResult(), 'q' => $q]);
    }

    #[Route('/nuovo', name: 'app_customer_new')]
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        return $this->form(new Customer(), $request, $em);
    }

    #[Route('/{id<\d+>}', name: 'app_customer_show')]
    public function show(Customer $customer, EntityManagerInterface $em): Response
    {
        return $this->render('customer/show.html.twig', [
            'customer' => $customer,
            'quotes' => $em->getRepository(Quote::class)->findBy(['customer' => $customer], ['date' => 'DESC', 'number' => 'DESC']),
            'invoices' => $em->getRepository(Invoice::class)->findBy(['customer' => $customer], ['date' => 'DESC', 'number' => 'DESC']),
            'contracts' => $em->getRepository(Contract::class)->findBy(['customer' => $customer], ['createdAt' => 'DESC']),
            'vault' => $em->getRepository(VaultEntry::class)->findBy(['customer' => $customer], ['category' => 'ASC', 'title' => 'ASC']),
            'accesses' => $em->getRepository(User::class)->findBy(['customer' => $customer], ['name' => 'ASC']),
            'confirmMinutes' => intdiv(VaultGuard::CONFIRM_TTL, 60),
        ], new Response(null, 200, ['Cache-Control' => 'no-store, private']));
    }

    #[Route('/{id<\d+>}/modifica', name: 'app_customer_edit')]
    public function edit(Customer $customer, Request $request, EntityManagerInterface $em): Response
    {
        return $this->form($customer, $request, $em);
    }

    #[Route('/{id<\d+>}/elimina', name: 'app_customer_delete', methods: ['POST'])]
    public function delete(Customer $customer, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('action', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $used = $em->getRepository(Quote::class)->count(['customer' => $customer]) + $em->getRepository(Invoice::class)->count(['customer' => $customer])
            + $em->getRepository(Contract::class)->count(['customer' => $customer]) + $em->getRepository(VaultEntry::class)->count(['customer' => $customer]);
        if ($used > 0) {
            $this->addFlash('error', 'Il cliente ha preventivi, fatture, contratti o accessi in cassaforte: non si può eliminare.');

            return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
        }
        $em->remove($customer);
        $em->flush();
        $this->addFlash('success', 'Cliente eliminato.');

        return $this->redirectToRoute('app_customers');
    }

    private function form(Customer $customer, Request $request, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(CustomerType::class, $customer);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $customer->normalize();
            $em->persist($customer);
            $em->flush();
            $this->addFlash('success', 'Cliente salvato.');

            return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
        }

        return $this->render('customer/form.html.twig', ['form' => $form, 'customer' => $customer]);
    }
}
