<?php

namespace App\Service;

use App\Entity\Customer;
use App\Entity\Notification;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/** Avvisi della campanella: li scrive chi registra un'azione, li legge la barra in alto. */
class Notifier
{
    /** Entro questo tempo la stessa azione sullo stesso documento non genera un secondo avviso (un PDF si scarica in più richieste). */
    private const REPEAT_WINDOW = '-30 minutes';

    public function __construct(private EntityManagerInterface $em, private RequestStack $requests, private LoggerInterface $logger)
    {
    }

    public function push(string $kind, string $title, ?string $detail = null, ?string $url = null, ?Customer $customer = null, ?string $actor = null, bool $always = false): void
    {
        try {
            if (!$always) {
                $same = $this->em->createQuery('SELECT COUNT(n.id) FROM '.Notification::class.' n WHERE n.kind = :k AND n.title = :t AND n.createdAt > :since')
                    ->setParameters(['k' => $kind, 't' => mb_substr($title, 0, 255), 'since' => new \DateTimeImmutable(self::REPEAT_WINDOW)])->getSingleScalarResult();
                if ($same > 0) {
                    return;
                }
            }
            $n = new Notification($kind, $title);
            $n->detail = $detail !== null ? mb_substr($detail, 0, 255) : null;
            $n->url = $url;
            $n->customer = $customer;
            $n->actor = $actor !== null ? mb_substr($actor, 0, 160) : null;
            $n->ip = $this->requests->getMainRequest()?->getClientIp();
            $this->em->persist($n);
            $this->em->flush();
        } catch (\Throwable $e) {
            // Un avviso mancato non deve mai bloccare l'azione del cliente
            $this->logger->error('Avviso non registrato: '.$e->getMessage());
        }
    }

    /** @return Notification[] */
    public function latest(int $limit = 12, int $offset = 0): array
    {
        return $this->em->createQuery('SELECT n, c FROM '.Notification::class.' n LEFT JOIN n.customer c ORDER BY n.id DESC')
            ->setMaxResults($limit)->setFirstResult($offset)->getResult();
    }

    public function unread(User $user): int
    {
        $qb = $this->em->createQueryBuilder()->select('COUNT(n.id)')->from(Notification::class, 'n');
        if ($user->notificationsSeenAt) {
            $qb->where('n.createdAt > :seen')->setParameter('seen', $user->notificationsSeenAt);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function markSeen(User $user): void
    {
        $user->notificationsSeenAt = new \DateTimeImmutable();
        $this->em->flush();
    }
}
