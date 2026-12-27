<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Applicazione esterna (Claude, ChatGPT…) registrata per collegarsi al server MCP. */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_client')]
class OAuthClient
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    public string $clientId;

    #[ORM\Column(length: 120)]
    public string $name = '';

    /** @var string[] */
    #[ORM\Column(type: 'json')]
    public array $redirectUris = [];

    /** Impronta del segreto, per le applicazioni che lo richiedono; null per i client pubblici (solo PKCE). */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $secretHash = null;

    #[ORM\Column(length: 45)]
    public string $registeredFrom = '';

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->clientId = bin2hex(random_bytes(16));
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    /** Confronto esatto; per gli indirizzi locali (app desktop) la porta può cambiare a ogni avvio. */
    public function allowsRedirect(string $uri): bool
    {
        foreach ($this->redirectUris as $registered) {
            if ($registered === $uri) {
                return true;
            }
            $a = parse_url($registered);
            $b = parse_url($uri);
            if ($a && $b && in_array($a['host'] ?? '', ['localhost', '127.0.0.1'], true) && ($a['scheme'] ?? '') === 'http'
                && ($b['scheme'] ?? '') === 'http' && ($a['host'] ?? '') === ($b['host'] ?? '') && ($a['path'] ?? '/') === ($b['path'] ?? '/') && !isset($b['query'])) {
                return true;
            }
        }

        return false;
    }
}
