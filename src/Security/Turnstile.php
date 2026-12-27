<?php

namespace App\Security;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Cloudflare Turnstile: controllo anti-robot sulla pagina di accesso. Spento finché mancano le chiavi. */
class Turnstile
{
    public function __construct(private HttpClientInterface $http, private string $siteKey, private string $secretKey)
    {
    }

    public function isEnabled(): bool
    {
        return $this->siteKey !== '' && $this->secretKey !== '';
    }

    public function siteKey(): string
    {
        return $this->siteKey;
    }

    public function verify(string $token, ?string $ip): bool
    {
        if ($token === '') {
            return false;
        }
        try {
            $data = $this->http->request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'body' => array_filter(['secret' => $this->secretKey, 'response' => $token, 'remoteip' => $ip]),
                'timeout' => 10,
            ])->toArray(false);
        } catch (ExceptionInterface) {
            return false;
        }

        return ($data['success'] ?? false) === true;
    }
}
