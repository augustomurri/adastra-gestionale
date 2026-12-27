<?php

namespace App\Entity;

use App\Enum\ContractStatus;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Contract
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    public Customer $customer;

    #[ORM\Column(length: 200)]
    public string $title = '';

    /** Numero o riferimento interno, facoltativo. */
    #[ORM\Column(length: 60, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(enumType: ContractStatus::class, length: 10)]
    public ContractStatus $status = ContractStatus::Draft;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $signedAt = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $startDate = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $endDate = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $notes = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Quote $quote = null;

    /** Nome del file sul disco (casuale); null se non è stato caricato un documento. */
    #[ORM\Column(length: 80, nullable: true)]
    public ?string $storedFile = null;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $originalFile = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(Customer $customer)
    {
        $this->customer = $customer;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function isVisibleToCustomer(): bool
    {
        return $this->status !== ContractStatus::Draft;
    }

    /** In vigore oggi: firmato e non ancora scaduto. */
    public function isExpired(): bool
    {
        return $this->status === ContractStatus::Signed && $this->endDate !== null && $this->endDate < new \DateTimeImmutable('today');
    }
}
