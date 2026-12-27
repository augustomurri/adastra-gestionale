<?php

namespace App\Entity;

use App\Enum\PaymentMethod;
use Doctrine\ORM\Mapping as ORM;

/** Un incasso registrato su una fattura: una fattura può averne più d'uno (acconti e saldo). */
#[ORM\Entity]
#[ORM\Table(name: 'payment')]
#[ORM\Index(columns: ['date'])]
class Payment
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Invoice $invoice;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 2)]
    public string $amount = '0.00';

    #[ORM\Column(type: 'date_immutable')]
    public \DateTimeImmutable $date;

    #[ORM\Column(length: 4, enumType: PaymentMethod::class)]
    public PaymentMethod $method = PaymentMethod::BankTransfer;

    /** Identificativo della transazione: CRO/TRN del bonifico, numero dell'assegno, riferimento della carta. */
    #[ORM\Column(length: 100, nullable: true)]
    public ?string $transactionId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $recordedBy = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(Invoice $invoice)
    {
        $this->invoice = $invoice;
        $this->date = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
}
