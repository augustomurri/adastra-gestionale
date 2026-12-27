<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Una spesa sostenuta, con il documento che la prova (fattura, ricevuta, scontrino). */
#[ORM\Entity]
#[ORM\Index(columns: ['date'])]
class Expense
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'date_immutable')]
    public \DateTimeImmutable $date;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $supplier = null;

    #[ORM\Column(length: 300, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $documentNumber = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ExpenseCategory $category = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Customer $customer = null;

    /** Totale pagato, IVA compresa. */
    #[ORM\Column(type: 'decimal', precision: 12, scale: 2)]
    public string $grossAmount = '0.00';

    #[ORM\Column(type: 'decimal', precision: 12, scale: 2)]
    public string $vatAmount = '0.00';

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $storedFile = null;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $originalFile = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $mimeType = null;

    /** I campi sono stati compilati dall'AI e nessuno li ha ancora confermati. */
    #[ORM\Column]
    public bool $toReview = false;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->date = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function netAmount(): string
    {
        return bcsub($this->grossAmount, $this->vatAmount, 2);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mimeType, 'image/');
    }
}
