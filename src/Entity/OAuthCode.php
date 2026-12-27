<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Codice di autorizzazione: vale pochi minuti e una volta sola. Nel database c'è solo la sua impronta. */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_code')]
class OAuthCode
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    public string $codeHash = '';

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public OAuthClient $client;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public User $user;

    #[ORM\Column(length: 500)]
    public string $redirectUri = '';

    #[ORM\Column(length: 128)]
    public string $codeChallenge = '';

    #[ORM\Column]
    public \DateTimeImmutable $expiresAt;

    public function __construct(OAuthClient $client, User $user)
    {
        $this->client = $client;
        $this->user = $user;
        $this->expiresAt = new \DateTimeImmutable('+5 minutes');
    }
}
