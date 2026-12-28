<?php

namespace App\Service\Vault;

use App\Entity\User;
use App\Entity\VaultAccessLog;
use App\Entity\VaultEntry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Regole per vedere una password: azione esplicita, conferma della propria password di accesso
 * (valida per pochi minuti), limite di tentativi, e una riga nel registro per ogni consultazione.
 */
class VaultGuard
{
    /** Per quanti secondi resta valida la conferma della password. */
    public const CONFIRM_TTL = 600;
    private const MAX_FAILURES = 5;
    private const MAX_VIEWS = 40;
    private const WINDOW = '-15 minutes';

    public function __construct(
        private VaultCipher $cipher,
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private \App\Service\AppMailer $mailer,
        private \App\Service\Notifier $notifier,
    ) {
    }

    public function reveal(VaultEntry $entry, User $user, Request $request): JsonResponse
    {
        $session = $request->getSession();
        $confirmed = (time() - (int) $session->get('vault_confirmed_at', 0)) < self::CONFIRM_TTL;

        if (!$confirmed) {
            if ($this->count($user, VaultAccessLog::DENIED) >= self::MAX_FAILURES) {
                return $this->json(['error' => 'Troppi tentativi non riusciti: riprova tra 15 minuti.'], 429);
            }
            $password = $request->request->getString('password');
            if ($password === '') {
                return $this->json(['needPassword' => true], 401);
            }
            if (!$this->hasher->isPasswordValid($user, $password)) {
                $this->log(VaultAccessLog::DENIED, $entry, $user, $request);

                return $this->json(['needPassword' => true, 'error' => 'Password non corretta.'], 403);
            }
            $session->set('vault_confirmed_at', time());
        }
        if ($this->count($user, VaultAccessLog::VIEW) >= self::MAX_VIEWS) {
            return $this->json(['error' => 'Hai consultato molte password in poco tempo: riprova tra qualche minuto.'], 429);
        }

        try {
            $secret = $this->cipher->decrypt($entry->secretCipher, $entry->uid);
            $notes = $entry->notesCipher !== null ? $this->cipher->decrypt($entry->notesCipher, $entry->uid) : null;
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], 500);
        }
        $this->log(VaultAccessLog::VIEW, $entry, $user, $request);

        return $this->json(['secret' => $secret, 'notes' => $notes]);
    }

    public function log(string $action, VaultEntry $entry, User $user, Request $request): void
    {
        $log = new VaultAccessLog($action);
        $log->entry = $action === VaultAccessLog::DELETED ? null : $entry;
        $log->entryTitle = $entry->title;
        $log->category = $entry->category->label();
        $log->customer = $entry->customer;
        $log->customerName = $entry->customer->name;
        $log->user = $user;
        $log->userName = $user->getName();
        $log->userEmail = $user->getEmail();
        $log->staff = $user->isStaff();
        $log->ip = (string) $request->getClientIp();
        $log->userAgent = mb_substr((string) $request->headers->get('User-Agent'), 0, 255) ?: null;
        if ($user->isStaff() && $action !== VaultAccessLog::DENIED) {
            $log->seenAt = $log->createdAt; // le azioni dello staff non generano avvisi
        }
        $this->em->persist($log);
        $this->em->flush();

        // Avviso allo staff per ogni consultazione fatta da un cliente
        if (!$user->isStaff() && in_array($action, [VaultAccessLog::VIEW, VaultAccessLog::DENIED], true)) {
            $this->notifier->push(
                \App\Entity\Notification::VAULT,
                sprintf('%s ha %s la password «%s»', $user->getName(), $action === VaultAccessLog::VIEW ? 'visualizzato' : 'provato ad aprire', $entry->title),
                $entry->customer->name.' · '.$entry->category->label(),
                '/cassaforte',
                $entry->customer,
                $user->getEmail(),
                true,
            );
            $staff = $this->em->getRepository(User::class)->findBy(['customer' => null, 'active' => true]);
            $this->mailer->send(
                array_map(fn (User $u) => $u->getEmail(), $staff),
                sprintf('Cassaforte: %s ha %s «%s»', $user->getName(), $action === VaultAccessLog::VIEW ? 'consultato' : 'provato ad aprire', $entry->title),
                'vault_view',
                ['log' => $log],
            );
        }
    }

    /** Righe del registro ancora da vedere: consultazioni dei clienti e conferme non riuscite. */
    public function unseen(): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(l.id) FROM '.VaultAccessLog::class.' l WHERE l.seenAt IS NULL')->getSingleScalarResult();
    }

    private function count(User $user, string $action): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(l.id) FROM '.VaultAccessLog::class.' l WHERE l.user = :u AND l.action = :a AND l.createdAt > :since')
            ->setParameters(['u' => $user, 'a' => $action, 'since' => new \DateTimeImmutable(self::WINDOW)])
            ->getSingleScalarResult();
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }
}
