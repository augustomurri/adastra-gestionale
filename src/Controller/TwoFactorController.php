<?php

namespace App\Controller;

use App\EventSubscriber\TwoFactorSubscriber;
use App\Security\Totp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Verifica in due passaggi: il codice all'accesso e la pagina «Sicurezza» dove si attiva e si disattiva. */
class TwoFactorController extends StaffController
{
    private const SETUP = 'totp_setup';
    private const ATTEMPTS = '2fa_attempts';
    private const MAX_ATTEMPTS = 5;

    public function __construct(private Totp $totp, private EntityManagerInterface $em)
    {
    }

    #[Route('/verifica', name: 'app_2fa_verify')]
    public function verify(Request $request, Security $security): Response
    {
        $session = $request->getSession();
        if (!$session->get(TwoFactorSubscriber::PENDING)) {
            return $this->redirectToRoute('app_entry');
        }
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            if ($this->totp->check($this->me(), $request->request->getString('code'))) {
                $this->em->flush();
                $session->remove(TwoFactorSubscriber::PENDING);
                $session->remove(self::ATTEMPTS);

                return $this->redirectToRoute('app_entry');
            }
            $attempts = $session->get(self::ATTEMPTS, 0) + 1;
            $session->set(self::ATTEMPTS, $attempts);
            if ($attempts >= self::MAX_ATTEMPTS) {
                $security->logout(false);
                $this->addFlash('success', 'Troppi codici sbagliati: accedi di nuovo.');

                return $this->redirectToRoute('app_login');
            }
            $error = 'Codice non valido. Controlla che l\'ora del telefono sia esatta e riprova con il codice più recente.';
        }

        return $this->render('security/verify.html.twig', ['error' => $error], new Response(null, $error ? 422 : 200));
    }

    #[Route('/sicurezza', name: 'app_security')]
    public function index(Request $request): Response
    {
        $user = $this->me();
        $secret = $user->hasTotp() ? null : $request->getSession()->get(self::SETUP);

        return $this->render('security/two_factor.html.twig', [
            'secret' => $secret,
            'secretGrouped' => $secret ? trim(chunk_split($secret, 4, ' ')) : null,
            'qr' => $secret ? $this->totp->qrSvg($secret, $user) : null,
            'codesLeft' => count($user->totpRecoveryCodes),
        ], new Response(null, 200, ['Cache-Control' => 'no-store, private']));
    }

    #[Route('/sicurezza/attiva', name: 'app_security_start', methods: ['POST'])]
    public function start(Request $request): Response
    {
        $this->checkToken($request);
        if (!$this->me()->hasTotp()) {
            $request->getSession()->set(self::SETUP, $this->totp->newSecret());
        }

        return $this->redirectToRoute('app_security');
    }

    #[Route('/sicurezza/conferma', name: 'app_security_confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        $this->checkToken($request);
        $user = $this->me();
        $secret = $request->getSession()->get(self::SETUP);
        if ($user->hasTotp() || !$secret) {
            return $this->redirectToRoute('app_security');
        }
        $step = $this->totp->matchStep($secret, $request->request->getString('code'));
        if ($step === null) {
            $this->addFlash('error', 'Il codice non corrisponde. Inquadra di nuovo il QR e inserisci il codice a 6 cifre che vedi ora nell\'app.');

            return $this->redirectToRoute('app_security');
        }
        $codes = $this->totp->enable($user, $secret);
        $user->totpLastStep = $step;
        $this->em->flush();
        $request->getSession()->remove(self::SETUP);

        return $this->render('security/two_factor_codes.html.twig', ['codes' => $codes], new Response(null, 200, ['Cache-Control' => 'no-store, private']));
    }

    #[Route('/sicurezza/annulla', name: 'app_security_cancel', methods: ['POST'])]
    public function cancel(Request $request): Response
    {
        $this->checkToken($request);
        $request->getSession()->remove(self::SETUP);

        return $this->redirectToRoute('app_security');
    }

    #[Route('/sicurezza/disattiva', name: 'app_security_disable', methods: ['POST'])]
    public function disable(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $this->checkToken($request);
        $user = $this->me();
        if (!$hasher->isPasswordValid($user, $request->request->getString('password'))) {
            $this->addFlash('error', 'Password non corretta: la verifica in due passaggi resta attiva.');
        } else {
            $this->totp->disable($user);
            $this->em->flush();
            $this->addFlash('success', 'Verifica in due passaggi disattivata.');
        }

        return $this->redirectToRoute('app_security');
    }

    #[Route('/sicurezza/non-ora', name: 'app_security_later', methods: ['POST'])]
    public function later(Request $request): Response
    {
        $this->checkToken($request);
        $this->me()->totpInviteDismissedAt = new \DateTimeImmutable();
        $this->em->flush();

        return $this->redirectToRoute('app_entry');
    }
}
