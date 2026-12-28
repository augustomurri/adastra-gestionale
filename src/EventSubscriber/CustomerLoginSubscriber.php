<?php

namespace App\EventSubscriber;

use App\Entity\Notification;
use App\Entity\User;
use App\Service\Notifier;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/** Avvisa il personale quando un cliente entra nella sua area riservata. */
class CustomerLoginSubscriber implements EventSubscriberInterface
{
    public function __construct(private Notifier $notifier, private UrlGeneratorInterface $urls)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLogin'];
    }

    public function onLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User || $user->isStaff() || $event->getFirewallName() !== 'main') {
            return;
        }
        $customer = $user->getCustomer();
        $this->notifier->push(Notification::LOGIN, $user->getName().' è entrato nell\'area riservata', $customer->name, $this->urls->generate('app_customer_show', ['id' => $customer->getId()]), $customer, $user->getEmail(), true);
    }
}
