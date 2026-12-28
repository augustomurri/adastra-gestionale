<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Credenziali con cui un cliente entra nella propria area riservata. */
#[Route('/clienti')]
class CustomerAccessController extends StaffController
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private \App\Service\AppMailer $mailer,
        private \App\Security\PasswordLink $links,
    )
    {
    }

    #[Route('/{id<\d+>}/utenti', name: 'app_customer_user_new', methods: ['POST'])]
    public function create(Customer $customer, Request $request, ValidatorInterface $validator): Response
    {
        $this->checkToken($request);
        $email = mb_strtolower(trim($request->request->getString('email')));
        $name = (string) self::text($request, 'name', 120);
        if ($name === '' || $email === '' || count($validator->validate($email, new Email())) > 0) {
            $this->addFlash('error', 'Indica nome ed email validi per l\'accesso del cliente.');
        } elseif ($existing = $this->em->getRepository(User::class)->findOneBy(['email' => $email])) {
            $this->addFlash('error', match (true) {
                $existing->isStaff() => sprintf('%s è l\'email con cui «%s» entra nel gestionale come personale di Adastra: la stessa email non può aprire anche un\'area clienti. Per questo cliente usa un\'altra email.', $email, $existing->getName()),
                $existing->getCustomer() === $customer => 'Questo cliente ha già un accesso con l\'email '.$email.': usa «Invia invito» o «Nuova password» qui sotto.',
                default => sprintf('L\'email %s è già l\'accesso del cliente «%s»: ogni email apre una sola area riservata.', $email, $existing->getCustomer()?->name),
            });
        } else {
            $user = (new User())->setEmail($email)->setName($name)->setCustomer($customer);
            $password = $this->newPassword($user);
            $this->em->persist($user);
            $this->em->flush();
            $sent = $this->invite($user);
            $this->addFlash('success', $sent
                ? sprintf('Accesso creato: abbiamo inviato a %s il collegamento per scegliere la password. Password provvisoria, se serve subito: %s', $email, $password)
                : sprintf('Accesso creato per %s, ma l\'email di invito non è partita. Password provvisoria da comunicare al cliente: %s', $email, $password));
        }

        return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
    }

    #[Route('/utenti/{id<\d+>}/password', name: 'app_customer_user_password', methods: ['POST'])]
    public function password(User $user, Request $request): Response
    {
        $customer = $this->guard($user, $request);
        $password = $this->newPassword($user);
        $this->em->flush();
        $this->addFlash('success', sprintf('Nuova password per %s: %s — comunicala al cliente ora: non verrà più mostrata.', $user->getEmail(), $password));

        return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
    }

    #[Route('/utenti/{id<\d+>}/invito', name: 'app_customer_user_invite', methods: ['POST'])]
    public function resend(User $user, Request $request): Response
    {
        $customer = $this->guard($user, $request);
        $sent = $this->invite($user);
        $this->addFlash($sent ? 'success' : 'error', $sent ? 'Invito inviato a '.$user->getEmail().'.' : 'L\'email di invito non è partita: controlla la configurazione della posta.');

        return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
    }

    /** Il cliente ha perso telefono e codici di riserva: si toglie la verifica, potrà riattivarla. */
    #[Route('/utenti/{id<\d+>}/due-fattori', name: 'app_customer_user_2fa', methods: ['POST'])]
    public function resetTwoFactor(User $user, Request $request, \App\Security\Totp $totp): Response
    {
        $customer = $this->guard($user, $request);
        $totp->disable($user);
        $this->em->flush();
        $this->addFlash('success', 'Verifica in due passaggi azzerata per '.$user->getEmail().': ora entra con la sola password.');

        return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
    }

    #[Route('/utenti/{id<\d+>}/stato', name: 'app_customer_user_toggle', methods: ['POST'])]
    public function toggle(User $user, Request $request): Response
    {
        $customer = $this->guard($user, $request);
        $user->setActive(!$user->isActive());
        $this->em->flush();
        $this->addFlash('success', $user->isActive() ? 'Accesso riattivato.' : 'Accesso sospeso: il cliente non può più entrare.');

        return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
    }

    #[Route('/utenti/{id<\d+>}/elimina', name: 'app_customer_user_delete', methods: ['POST'])]
    public function delete(User $user, Request $request): Response
    {
        $customer = $this->guard($user, $request);
        $this->em->remove($user);
        $this->em->flush();
        $this->addFlash('success', 'Accesso eliminato.');

        return $this->redirectToRoute('app_customer_show', ['id' => $customer->getId()]);
    }

    private function invite(User $user): bool
    {
        return $this->mailer->send($user->getEmail(), 'La tua area riservata Adastra', 'invite', [
            'name' => $user->getName(),
            'login' => $user->getEmail(),
            'customerName' => $user->getCustomer()->name,
            'link' => $this->links->create($user),
            'days' => \App\Security\PasswordLink::DAYS,
        ]);
    }

    private function guard(User $user, Request $request): Customer
    {
        $this->checkToken($request);
        if ($user->getCustomer() === null) {
            throw $this->createNotFoundException();
        }

        return $user->getCustomer();
    }

    private function newPassword(User $user): string
    {
        $password = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
        $user->setPassword($this->hasher->hashPassword($user, $password));

        return $password;
    }
}
