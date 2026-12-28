<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Un avviso per il personale: qualcosa che un cliente o un assistente AI ha fatto nel gestionale. */
#[ORM\Entity]
#[ORM\Table(name: 'notification')]
#[ORM\Index(columns: ['created_at'])]
class Notification
{
    public const VAULT = 'vault';
    public const INVOICE = 'invoice';
    public const QUOTE = 'quote';
    public const CONTRACT = 'contract';
    public const LOGIN = 'login';
    public const PASSWORD = 'password';
    public const AI = 'ai';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    public string $kind;

    #[ORM\Column(length: 255)]
    public string $title;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $detail = null;

    /** Pagina del gestionale da aprire toccando l'avviso. */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $url = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Customer $customer = null;

    #[ORM\Column(length: 160, nullable: true)]
    public ?string $actor = null;

    #[ORM\Column(length: 45, nullable: true)]
    public ?string $ip = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(string $kind, string $title)
    {
        $this->kind = $kind;
        $this->title = mb_substr($title, 0, 255);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
