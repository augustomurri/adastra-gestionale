<?php

namespace App\Twig;

use App\Util\Money;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class AppExtension extends AbstractExtension
{
    public function __construct(private \App\Service\Vault\VaultGuard $vault, private \App\Service\Notifier $notifier)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('vault_unseen', fn (): int => $this->vault->unseen()),
            new TwigFunction('bell', fn (\App\Entity\User $user): array => ['unread' => $this->notifier->unread($user), 'items' => $this->notifier->latest(12), 'seenAt' => $user->notificationsSeenAt]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('money', fn ($v, int $decimals = 2) => number_format((float) $v, $decimals, ',', '.').' €'),
            new TwigFilter('price', function ($v) {
                // Fino a 4 decimali, ma almeno 2: "12,50", "0,085"
                $s = number_format((float) $v, 4, ',', '.');

                return preg_replace('/0{1,2}$/', '', $s).' €';
            }),
            new TwigFilter('qty', fn ($v) => Money::trim((string) $v)),
            new TwigFilter('group_by_category', function (iterable $services): array {
                $groups = [];
                foreach ($services as $s) {
                    $groups[(string) $s->category][] = $s;
                }

                return $groups;
            }),
            new TwigFilter('ago', function (\DateTimeInterface $d): string {
                $s = time() - $d->getTimestamp();
                if ($s < 90) {
                    return 'adesso';
                }
                if ($s < 3600) {
                    return round($s / 60).' min fa';
                }
                if ($d->format('Y-m-d') === date('Y-m-d')) {
                    return 'oggi alle '.$d->format('H:i');
                }
                if ($d->format('Y-m-d') === date('Y-m-d', strtotime('-1 day'))) {
                    return 'ieri alle '.$d->format('H:i');
                }

                return $d->format('d/m/Y H:i');
            }),
            new TwigFilter('dmy', fn (?\DateTimeInterface $d) => $d ? $d->format('d/m/Y') : '—'),
        ];
    }
}
