<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $auth, \App\Security\Turnstile $turnstile): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_entry');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $auth->getLastUsername(),
            'error' => $auth->getLastAuthenticationError(),
            'turnstileKey' => $turnstile->isEnabled() ? $turnstile->siteKey() : null,
        ]);
    }

    /** Pagina aperta dal collegamento ricevuto per email: il cliente sceglie la propria password. */
    #[Route('/imposta-password', name: 'app_set_password')]
    public function setPassword(
        \Symfony\Component\HttpFoundation\Request $request,
        \App\Security\PasswordLink $links,
        \Doctrine\ORM\EntityManagerInterface $em,
        \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher,
        \App\Service\Notifier $notifier,
    ): Response {
        $user = $em->getRepository(\App\Entity\User::class)->find((int) filter_var($request->query->get('u'), FILTER_VALIDATE_INT));
        if (!$links->isValid($request, $user)) {
            return $this->render('security/set_password.html.twig', ['valid' => false, 'errors' => []], new Response(null, 410));
        }
        $errors = [];
        if ($request->isMethod('POST')) {
            $new = $request->request->getString('new');
            if (mb_strlen($new) < 10) {
                $errors[] = 'La password deve avere almeno 10 caratteri.';
            } elseif ($new !== $request->request->getString('repeat')) {
                $errors[] = 'Le due password non coincidono.';
            } else {
                $user->setPassword($hasher->hashPassword($user, $new));
                $em->flush();
                if ($customer = $user->getCustomer()) {
                    $notifier->push(\App\Entity\Notification::PASSWORD, $user->getName().' ha scelto la password dal collegamento di invito', $customer->name, $this->generateUrl('app_customer_show', ['id' => $customer->getId()]), $customer, $user->getEmail(), true);
                }
                $this->addFlash('success', 'Password salvata: ora puoi accedere.');

                return $this->redirectToRoute('app_login');
            }
        }

        return $this->render('security/set_password.html.twig', ['valid' => true, 'errors' => $errors, 'email' => $user->getEmail()], new Response(null, $errors ? 422 : 200));
    }

    /** Dopo l'accesso: lo staff va al gestionale, il cliente alla sua area riservata. */
    #[Route('/entra', name: 'app_entry')]
    public function entry(): Response
    {
        return $this->redirectToRoute($this->isGranted('ROLE_STAFF') ? 'app_dashboard' : 'portal_home');
    }

    #[Route('/logout', name: 'app_logout')]
    public function logout(): never
    {
        throw new \LogicException('Gestito dal firewall.');
    }
}
