<?php

namespace App\Controller;

use App\Entity\OAuthToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Collegamenti con gli assistenti AI (server MCP): indirizzo da usare, applicazioni autorizzate, revoca. */
#[Route('/impostazioni/collegamenti')]
class ConnectionController extends StaffController
{
    #[Route('', name: 'app_settings_connections')]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $token = $em->find(OAuthToken::class, $request->request->getInt('id'));
            if ($token && $token->revokedAt === null) {
                $token->revokedAt = new \DateTimeImmutable();
                $em->flush();
                $this->addFlash('success', 'Collegamento con «'.$token->client->name.'» revocato.');
            }

            return $this->redirectToRoute('app_settings_connections');
        }

        return $this->render('settings/connections.html.twig', [
            'tokens' => $em->createQuery('SELECT t, c, u FROM '.OAuthToken::class.' t JOIN t.client c JOIN t.user u WHERE t.revokedAt IS NULL AND t.refreshExpiresAt > :now ORDER BY t.createdAt DESC')
                ->setParameter('now', new \DateTimeImmutable())->getResult(),
            'url' => rtrim((string) $this->getParameter('app.url'), '/').'/mcp',
        ]);
    }
}
