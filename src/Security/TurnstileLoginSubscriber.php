<?php

namespace App\Security;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/** Prima di controllare la password, l'accesso dal modulo deve superare la verifica Turnstile. */
class TurnstileLoginSubscriber implements EventSubscriberInterface
{
    public function __construct(private Turnstile $turnstile, private RequestStack $requests)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [CheckPassportEvent::class => ['check', 2000]];
    }

    public function check(CheckPassportEvent $event): void
    {
        $request = $this->requests->getMainRequest();
        if (!$this->turnstile->isEnabled() || !$request || !$event->getPassport()->hasBadge(PasswordCredentials::class)) {
            return;
        }
        if (!$this->turnstile->verify($request->request->getString('cf-turnstile-response'), $request->getClientIp())) {
            throw new CustomUserMessageAuthenticationException('Verifica di sicurezza non riuscita: riprova.');
        }
    }
}
