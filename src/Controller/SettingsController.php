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

    #[Route('/posta', name: 'app_settings_mail')]
    public function mail(Request $request, CompanyProvider $provider, EntityManagerInterface $em, \App\Service\AppMailer $mailer): Response
    {
        $company = $provider->get();
        $errors = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('action', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $text = static fn (string $k, int $max): ?string => (($v = mb_substr(trim($request->request->getString($k)), 0, $max)) === '' ? null : $v);
            $host = $text('host', 190);
            if ($request->request->has('remove') || $host === null) {
                $company->smtpHost = $company->smtpPort = $company->smtpEncryption = $company->smtpUsername = $company->smtpPassword = $company->smtpFromEmail = $company->smtpFromName = null;
                $em->flush();
                $this->addFlash('success', 'Server SMTP rimosso.');

                return $this->redirectToRoute('app_settings_mail');
            }
            $encryption = $request->request->getString('encryption');
            $port = $request->request->getInt('port');
            $from = $text('fromEmail', 190);
            if (!preg_match('/^[a-z0-9.-]+$/i', $host)) {
                $errors[] = 'Il server deve essere un nome come smtps.aruba.it, senza http:// e senza spazi.';
            }
            if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) {
                $errors[] = 'Scegli il tipo di cifratura.';
            }
            if ($port < 1 || $port > 65535) {
                $errors[] = 'Indica la porta (di solito 465 con SSL, 587 con STARTTLS).';
            }
            if ($from !== null && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'L\'indirizzo del mittente non è un\'email valida.';
            }
            $company->smtpHost = $host;
            $company->smtpPort = $port ?: null;
            $company->smtpEncryption = $encryption;
            $company->smtpUsername = $text('username', 190);
            $company->smtpFromEmail = $from;
            $company->smtpFromName = $text('fromName', 100);
            $password = $request->request->getString('password');
            if ($password !== '') {
                $company->smtpPassword = $mailer->encryptPassword($password);
            } elseif ($company->smtpUsername === null) {
                $company->smtpPassword = null;
            }
            if (!$errors) {
                $em->persist($company);
                $em->flush();
                if ($request->request->has('test')) {
                    $to = $this->getUser()->getEmail();
                    if ($mailer->send($to, 'Prova della posta in uscita', 'test')) {
                        $this->addFlash('success', 'Impostazioni salvate ed email di prova inviata a '.$to.'.');
                    } else {
                        $this->addFlash('error', 'Impostazioni salvate, ma l\'email di prova non è partita: '.$mailer->lastError);
                    }
                } else {
                    $this->addFlash('success', 'Impostazioni della posta salvate.');
                }

                return $this->redirectToRoute('app_settings_mail');
            }
            if ($em->contains($company)) {
                $em->refresh($company);
            }
        }

        return $this->render('settings/mail.html.twig', ['company' => $company, 'errors' => $errors, 'mode' => $mailer->mode(), 'posted' => $request->request->all()], new Response(null, $errors ? 422 : 200));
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
