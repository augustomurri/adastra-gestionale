<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Verifica in due passaggi: dopo email e password, chi l'ha attivata resta fermo
 * sulla pagina del codice finché non lo inserisce. Nessun'altra pagina si apre prima.
 */
class TwoFactorSubscriber implements EventSubscriberInterface
{
    public const PENDING = '2fa_pending';
    private const OPEN_ROUTES = ['app_2fa_verify', 'app_logout'];

    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLogin',
            // dopo il firewall (priorità 8), prima del controller
            KernelEvents::REQUEST => ['onRequest', 4],
        ];
    }

    public function onLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User && $user->hasTotp() && $event->getFirewallName() === 'main') {
            $event->getRequest()->getSession()->set(self::PENDING, true);
        }
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasPreviousSession() || !$request->getSession()->get(self::PENDING)) {
            return;
        }
        if (in_array($request->attributes->get('_route'), self::OPEN_ROUTES, true)) {
            return;
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_2fa_verify')));
    }
}
