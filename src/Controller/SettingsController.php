<?php

namespace App\Controller;

use App\Entity\Counter;
use App\Entity\User;
use App\Form\CompanyType;
use App\Form\UserType;
use App\Repository\UserRepository;
use App\Service\CompanyProvider;
use App\Service\Numbering;
use App\Service\Sdi\SdiTransportInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/impostazioni')]
class SettingsController extends AbstractController
{
    #[Route('', name: 'app_settings')]
    public function company(Request $request, CompanyProvider $provider, EntityManagerInterface $em, SdiTransportInterface $transport): Response
    {
        $company = $provider->get();
        $form = $this->createForm(CompanyType::class, $company);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($company);
            $em->flush();
            $this->addFlash('success', 'Dati dell\'azienda salvati.');

            return $this->redirectToRoute('app_settings');
        }

        return $this->render('settings/company.html.twig', [
            'form' => $form,
            'sdiConfigured' => $transport->isConfigured(),
            'sdiProvider' => $transport->name(),
        ]);
    }

    #[Route('/numerazione', name: 'app_settings_numbering')]
    public function numbering(Request $request, Numbering $numbering, EntityManagerInterface $em): Response
    {
        $year = (int) date('Y');
        $counters = [
            Counter::INVOICE => $numbering->counter(Counter::INVOICE, $year),
            Counter::QUOTE => $numbering->counter(Counter::QUOTE, $year),
        ];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('action', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            foreach ($counters as $type => $counter) {
                $max = (int) $em->getConnection()->fetchOne(
                    'SELECT COALESCE(MAX(number), 0) FROM '.($type === Counter::INVOICE ? 'invoice' : 'quote').' WHERE year = ?', [$year]
                );
                $next = max(1, $request->request->getInt('next_'.$type, $counter->getLast() + 1));
                if ($next <= $max) {
                    $this->addFlash('error', sprintf('Il numero %d è già usato nel %d: il prossimo deve essere almeno %d.', $next, $year, $max + 1));

                    return $this->redirectToRoute('app_settings_numbering');
                }
                $counter->setLast($next - 1);
            }
            $em->flush();
            $this->addFlash('success', 'Numerazione aggiornata.');

            return $this->redirectToRoute('app_settings_numbering');
        }

        return $this->render('settings/numbering.html.twig', ['counters' => $counters, 'year' => $year]);
    }

    #[Route('/utenti', name: 'app_settings_users')]
    public function users(UserRepository $repo): Response
    {
        return $this->render('settings/users.html.twig', ['users' => $repo->findBy(['customer' => null], ['name' => 'ASC'])]);
    }

    #[Route('/utenti/nuovo', name: 'app_settings_user_new')]
    #[Route('/utenti/{id<\d+>}', name: 'app_settings_user_edit')]
    public function user(Request $request, EntityManagerInterface $em, UserPasswordHasherInterface $hasher, ?User $user = null): Response
    {
        if ($user?->getCustomer() !== null) {
            throw $this->createNotFoundException();
        }
        $new = $user === null;
        $user ??= new User();
        $form = $this->createForm(UserType::class, $user, ['is_new' => $new]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($user === $this->getUser() && !$user->isActive()) {
                $user->setActive(true);
                $this->addFlash('error', 'Non puoi disattivare il tuo stesso utente.');
            }
            if ($password = $form->get('plainPassword')->getData()) {
                $user->setPassword($hasher->hashPassword($user, $password));
            }
            $em->persist($user);
            $em->flush();
            $this->addFlash('success', 'Utente salvato.');

            return $this->redirectToRoute('app_settings_users');
        }

        return $this->render('settings/user.html.twig', ['form' => $form, 'new' => $new]);
    }
}
