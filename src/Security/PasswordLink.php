<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;

/**
 * Collegamento firmato per scegliere la password: scade, e smette di valere appena la password cambia
 * (contiene un'impronta di quella attuale), quindi si usa una volta sola.
 */
class PasswordLink
{
    public const DAYS = 7;

    public function __construct(private UriSigner $signer, private string $appUrl)
    {
    }

    public function create(User $user): string
    {
        $url = rtrim($this->appUrl, '/').'/imposta-password?'.http_build_query(['u' => $user->getId(), 'k' => $this->fingerprint($user)]);

        return $this->signer->sign($url, new \DateTimeImmutable('+'.self::DAYS.' days'));
    }

    public function isValid(Request $request, ?User $user): bool
    {
        if ($user === null || !$user->isActive()) {
            return false;
        }
        $query = $request->query->all();
        $url = rtrim($this->appUrl, '/').$request->getPathInfo().'?'.http_build_query($query);

        return $this->signer->check($url) && hash_equals($this->fingerprint($user), (string) ($query['k'] ?? ''));
    }

    private function fingerprint(User $user): string
    {
        return substr(hash('sha256', $user->getPassword()), 0, 20);
    }
}
