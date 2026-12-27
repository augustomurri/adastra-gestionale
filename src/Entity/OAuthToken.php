<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Un collegamento autorizzato: la coppia di token di un'applicazione per un utente. Si salvano solo le impronte. */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_token')]
class OAuthToken
{
    public const ACCESS_TTL = 3600;
    public const REFRESH_DAYS = 90;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public OAuthClient $client;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public User $user;

    #[ORM\Column(length: 64, unique: true)]
    public string $accessHash = '';

    #[ORM\Column(length: 64, unique: true)]
    public string $refreshHash = '';

    #[ORM\Column]
    public \DateTimeImmutable $accessExpiresAt;

    #[ORM\Column]
    public \DateTimeImmutable $refreshExpiresAt;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $revokedAt = null;

    public function __construct(OAuthClient $client, User $user)
    {
        $this->client = $client;
        $this->user = $user;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    /** Genera una nuova coppia di token e restituisce i valori in chiaro, da consegnare una volta sola. */
    public function rotate(): array
    {
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $this->accessHash = hash('sha256', $access);
        $this->refreshHash = hash('sha256', $refresh);
        $this->accessExpiresAt = new \DateTimeImmutable('+'.self::ACCESS_TTL.' seconds');
        $this->refreshExpiresAt = new \DateTimeImmutable('+'.self::REFRESH_DAYS.' days');

        return [$access, $refresh];
    }

    public function isActive(): bool
    {
        return $this->revokedAt === null && $this->refreshExpiresAt > new \DateTimeImmutable() && $this->user->isActive() && $this->user->isStaff();
    }
}
