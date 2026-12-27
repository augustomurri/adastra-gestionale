<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Registro della cassaforte: chi ha fatto cosa, da dove e quando.
 * Nomi e titoli sono copiati nella riga, così il registro resta leggibile anche se l'accesso o l'utente vengono eliminati.
 */
#[ORM\Entity]
#[ORM\Index(columns: ['created_at'])]
#[ORM\Index(columns: ['seen_at', 'staff'])]
class VaultAccessLog
{
    public const VIEW = 'vista';
    public const DENIED = 'conferma_fallita';
    public const CREATED = 'creata';
    public const UPDATED = 'modificata';
    public const DELETED = 'eliminata';

    public const LABELS = [
        self::VIEW => 'Password vista',
        self::DENIED => 'Conferma non riuscita',
        self::CREATED => 'Accesso creato',
        self::UPDATED => 'Accesso modificato',
        self::DELETED => 'Accesso eliminato',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    public string $action;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?VaultEntry $entry = null;

    #[ORM\Column(length: 160)]
    public string $entryTitle = '';

    #[ORM\Column(length: 40)]
    public string $category = '';

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Customer $customer = null;

    #[ORM\Column(length: 200)]
    public string $customerName = '';

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $user = null;

    #[ORM\Column(length: 120)]
    public string $userName = '';

    #[ORM\Column(length: 180)]
    public string $userEmail = '';

    /** true = utente di Adastra, false = cliente dall'area riservata. */
    #[ORM\Column]
    public bool $staff = false;

    #[ORM\Column(length: 45)]
    public string $ip = '';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $userAgent = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    /** Quando un amministratore ha visto la riga nel registro; null = ancora da vedere. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $seenAt = null;

    public function __construct(string $action)
    {
        $this->action = $action;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function actionLabel(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }
}
