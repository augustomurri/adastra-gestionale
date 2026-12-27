<?php

namespace App\Entity;

use App\Enum\QuoteStatus;
use App\Repository\QuoteRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: QuoteRepository::class)]
#[ORM\UniqueConstraint(columns: ['year', 'number'])]
class Quote extends AbstractDocument
{
    #[ORM\Column(enumType: QuoteStatus::class, length: 10)]
    public QuoteStatus $status = QuoteStatus::Draft;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $validUntil = null;

    /** Condizioni (pagamento, tempi, esclusioni) stampate in fondo al preventivo. */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $terms = null;

    /** @var Collection<int, QuoteLine> */
    #[ORM\OneToMany(targetEntity: QuoteLine::class, mappedBy: 'quote', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    #[Assert\Valid]
    #[Assert\Count(min: 1, minMessage: 'Aggiungi almeno una riga.')]
    private Collection $lines;

    /** @var Collection<int, Invoice> */
    #[ORM\OneToMany(targetEntity: Invoice::class, mappedBy: 'quote')]
    private Collection $invoices;

    public function __construct()
    {
        parent::__construct();
        $this->lines = new ArrayCollection();
        $this->invoices = new ArrayCollection();
    }

    public function getLines(): Collection { return $this->lines; }
    public function getInvoices(): Collection { return $this->invoices; }

    public function newLine(): QuoteLine
    {
        $line = new QuoteLine();
        $line->quote = $this;

        return $line;
    }

    public function isExpired(): bool
    {
        return $this->validUntil !== null
            && in_array($this->status, [QuoteStatus::Draft, QuoteStatus::Sent], true)
            && $this->validUntil < new \DateTimeImmutable('today');
    }
}
