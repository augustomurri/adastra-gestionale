<?php

namespace App\Controller;

use App\Entity\Notification;
use App\Service\Notifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/notifiche')]
class NotificationController extends StaffController
{
    private const PER_PAGE = 50;

    #[Route('', name: 'app_notifications')]
    public function index(Request $request, Notifier $notifier, EntityManagerInterface $em): Response
    {
        $page = max(1, $request->query->getInt('pagina', 1));
        $seenAt = $this->me()->notificationsSeenAt;
        $items = $notifier->latest(self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $total = $em->getRepository(Notification::class)->count([]);
        $notifier->markSeen($this->me());

        return $this->render('notification/index.html.twig', [
            'items' => $items, 'seenAt' => $seenAt, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'total' => $total,
        ]);
    }

    /** Chiamata dalla campanella quando si apre la tendina. */
    #[Route('/viste', name: 'app_notifications_seen', methods: ['POST'])]
    public function seen(Request $request, Notifier $notifier): Response
    {
        $this->checkToken($request);
        $notifier->markSeen($this->me());

        return new Response(null, 204);
    }
}
