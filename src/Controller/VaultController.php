<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Entity\VaultAccessLog;
use App\Entity\VaultEntry;
use App\Enum\VaultCategory;
use App\Service\Vault\VaultCipher;
use App\Service\Vault\VaultGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Cassaforte: gli accessi dei clienti (cifrati) e il registro di chi li consulta. */
class VaultController extends StaffController
{
    public function __construct(private EntityManagerInterface $em, private VaultGuard $guard, private VaultCipher $cipher)
    {
    }

    /** Registro delle consultazioni. Aprirlo segna come viste le righe nuove. */
    #[Route('/cassaforte', name: 'app_vault')]
    public function log(Request $request): Response
    {
        $customerId = $request->query->getInt('cliente');
        $only = $request->query->getString('chi');
        $qb = $this->em->createQueryBuilder()->select('l')->from(VaultAccessLog::class, 'l')->orderBy('l.id', 'DESC')->setMaxResults(300);
        if ($customerId) {
            $qb->andWhere('l.customer = :c')->setParameter('c', $customerId);
        }
        if ($only === 'clienti') {
            $qb->andWhere('l.staff = false');
        } elseif ($only === 'staff') {
            $qb->andWhere('l.staff = true');
        }
        $logs = $qb->getQuery()->getResult();
        $newIds = array_map(fn (VaultAccessLog $l) => $l->getId(), array_filter($logs, fn (VaultAccessLog $l) => $l->seenAt === null));

        $response = $this->render('vault/log.html.twig', [
            'logs' => $logs,
            'newIds' => $newIds,
            'customers' => $this->em->getRepository(Customer::class)->findBy([], ['name' => 'ASC']),
            'customerId' => $customerId,
            'only' => $only,
            'entries' => $this->em->createQuery('SELECT COUNT(e.id) FROM '.VaultEntry::class.' e')->getSingleScalarResult(),
            'ready' => $this->cipher->isReady(),
        ]);
        if ($newIds) {
            $this->em->createQuery('UPDATE '.VaultAccessLog::class.' l SET l.seenAt = :now WHERE l.id IN (:ids)')
                ->setParameters(['now' => new \DateTimeImmutable(), 'ids' => $newIds])->execute();
        }

        return $response;
    }

    #[Route('/clienti/{id<\d+>}/cassaforte/nuovo', name: 'app_vault_new')]
    public function new(Customer $customer, Request $request): Response
    {
        return $this->form(new VaultEntry($customer), $request, true);
    }

    #[Route('/cassaforte/{id<\d+>}', name: 'app_vault_edit')]
    public function edit(VaultEntry $entry, Request $request): Response
    {
        return $this->form($entry, $request, false);
    }

    #[Route('/cassaforte/{id<\d+>}/mostra', name: 'app_vault_reveal', methods: ['POST'])]
    public function reveal(VaultEntry $entry, Request $request): Response
    {
        $this->checkToken($request);

        return $this->guard->reveal($entry, $this->me(), $request);
    }

    #[Route('/cassaforte/{id<\d+>}/elimina', name: 'app_vault_delete', methods: ['POST'])]
    public function delete(VaultEntry $entry, Request $request): Response
    {
        $this->checkToken($request);
        $customerId = $entry->customer->getId();
        $this->guard->log(VaultAccessLog::DELETED, $entry, $this->me(), $request);
        $this->em->remove($entry);
        $this->em->flush();
        $this->addFlash('success', 'Accesso eliminato dalla cassaforte.');

        return $this->redirectToRoute('app_customer_show', ['id' => $customerId]);
    }

    private function form(VaultEntry $entry, Request $request, bool $new): Response
    {
        $errors = [];
        if (!$this->cipher->isReady()) {
            $errors[] = 'La chiave della cassaforte non è configurata sul server: non si possono salvare password.';
        } elseif ($request->isMethod('POST')) {
            $this->checkToken($request);
            $entry->category = VaultCategory::tryFrom($request->request->getString('category')) ?? VaultCategory::Other;
            $entry->title = (string) self::text($request, 'title', 160);
            $entry->url = self::text($request, 'url', 300);
            $entry->username = self::text($request, 'username', 200);
            $secret = (string) $request->request->get('secret');
            $notes = trim((string) $request->request->get('notes'));

            if ($entry->title === '') {
                $errors[] = 'Indica a cosa serve questo accesso (es. «cPanel sito principale»).';
            }
            if ($new && $secret === '') {
                $errors[] = 'Indica la password o il codice da custodire.';
            }
            if (strlen($secret) > 4000 || strlen($notes) > 8000) {
                $errors[] = 'Testo troppo lungo.';
            }
            if (!$errors) {
                if ($secret !== '') {
                    $entry->secretCipher = $this->cipher->encrypt($secret, $entry->uid);
                }
                if ($new || $request->request->getBoolean('changeNotes')) {
                    $entry->notesCipher = $notes !== '' ? $this->cipher->encrypt($notes, $entry->uid) : null;
                }
                $entry->updatedAt = new \DateTimeImmutable();
                $this->em->persist($entry);
                $this->em->flush();
                $this->guard->log($new ? VaultAccessLog::CREATED : VaultAccessLog::UPDATED, $entry, $this->me(), $request);
                $this->addFlash('success', 'Accesso salvato in cassaforte.');

                return $this->redirectToRoute('app_customer_show', ['id' => $entry->customer->getId()]);
            }
        }

        return $this->render('vault/form.html.twig', [
            'entry' => $entry,
            'new' => $new,
            'errors' => $errors,
            'categories' => VaultCategory::cases(),
        ], new Response(null, $errors && $request->isMethod('POST') ? 422 : 200, ['Cache-Control' => 'no-store, private']));
    }
}
