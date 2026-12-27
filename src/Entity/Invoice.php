<?php

namespace App\Entity;

use App\Enum\DocumentType;
use App\Enum\InvoiceStatus;
use App\Enum\PaymentMethod;
use App\Enum\SdiStatus;
use App\Repository\InvoiceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: InvoiceRepository::class)]
#[ORM\UniqueConstraint(columns: ['year', 'number'])]
#[ORM\Index(columns: ['sdi_id'])]
class Invoice extends AbstractDocument
{
    #[ORM\Column(enumType: DocumentType::class, length: 4)]
    public DocumentType $type = DocumentType::Invoice;

    #[ORM\Column(enumType: InvoiceStatus::class, length: 10)]
    public InvoiceStatus $status = InvoiceStatus::Draft;

    #[ORM\Column(enumType: PaymentMethod::class, length: 4)]
    public PaymentMethod $paymentMethod = PaymentMethod::BankTransfer;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column]
    public bool $splitPayment = false;

    /** Imposta di bollo da 2 € assolta in modo virtuale (calcolata dalle righe). */
    #[ORM\Column]
    public bool $stampDuty = false;

    /** Importo che il cliente deve pagare: il totale, meno l'IVA in caso di scissione dei pagamenti. */
    #[ORM\Column(type: 'decimal', precision: 14, scale: 2)]
    public string $amountDue = '0.00';

    /** Quanto è già stato coperto: incassi registrati più note di credito emesse. Lo aggiorna il servizio Payments. */
    #[ORM\Column(type: 'decimal', precision: 14, scale: 2, options: ['default' => '0.00'])]
    public string $settledAmount = '0.00';

    #[ORM\Column(length: 15, nullable: true)]
    #[Assert\Length(max: 15)]
    public ?string $cig = null;

    #[ORM\Column(length: 15, nullable: true)]
    #[Assert\Length(max: 15)]
    public ?string $cup = null;

    /** Numero dell'ordine o del contratto del cliente. */
    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    public ?string $orderNumber = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $orderDate = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $paidAt = null;

    #[ORM\ManyToOne(inversedBy: 'invoices')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?Quote $quote = null;

    /** Per una nota di credito: la fattura stornata. */
    #[ORM\ManyToOne(inversedBy: 'creditNotes')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?Invoice $relatedInvoice = null;

    /** Dati del cliente congelati all'emissione. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $customerSnapshot = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $issuedAt = null;

    #[ORM\Column(enumType: SdiStatus::class, length: 20)]
    public SdiStatus $sdiStatus = SdiStatus::None;

    /** Identificativo assegnato dall'intermediario o da SDI. */
    #[ORM\Column(length: 80, nullable: true)]
    public ?string $sdiId = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $sdiFileName = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $sdiMessage = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $sdiSentAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $sdiUpdatedAt = null;

    /** Numero di invii a SDI: fa parte del nome del file, che deve essere sempre diverso. */
    #[ORM\Column(type: 'smallint')]
    public int $sdiAttempts = 0;

    /** @var Collection<int, InvoiceLine> */
    #[ORM\OneToMany(targetEntity: InvoiceLine::class, mappedBy: 'invoice', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    #[Assert\Valid]
    #[Assert\Count(min: 1, minMessage: 'Aggiungi almeno una riga.')]
    private Collection $lines;

    /** @var Collection<int, Payment> */
    #[ORM\OneToMany(targetEntity: Payment::class, mappedBy: 'invoice')]
    #[ORM\OrderBy(['date' => 'ASC', 'id' => 'ASC'])]
    private Collection $payments;

    /** @var Collection<int, Invoice> note di credito che stornano questa fattura */
    #[ORM\OneToMany(targetEntity: Invoice::class, mappedBy: 'relatedInvoice')]
    private Collection $creditNotes;

    public function __construct()
    {
        parent::__construct();
        $this->lines = new ArrayCollection();
        $this->payments = new ArrayCollection();
        $this->creditNotes = new ArrayCollection();
    }

    public function getPayments(): Collection { return $this->payments; }
    public function getCreditNotes(): Collection { return $this->creditNotes; }

    public function paidTotal(): string
    {
        return array_reduce($this->payments->toArray(), fn (string $c, Payment $p) => bcadd($c, $p->amount, 2), '0.00');
    }

    /** Totale delle note di credito emesse (le bozze non contano). */
    public function creditedTotal(): string
    {
        return array_reduce($this->creditNotes->toArray(), fn (string $c, Invoice $n) => $n->isDraft() ? $c : bcadd($c, $n->amountDue, 2), '0.00');
    }

    /** Quanto resta da incassare. */
    public function residual(): string
    {
        $left = bcsub($this->amountDue, $this->settledAmount, 2);

        return bccomp($left, '0', 2) > 0 ? $left : '0.00';
    }

    /** Stornata per intero da note di credito, senza che sia stato incassato nulla. */
    public function isCancelled(): bool
    {
        return !$this->isDraft() && $this->payments->isEmpty() && bccomp($this->amountDue, '0', 2) > 0 && bccomp($this->creditedTotal(), $this->amountDue, 2) >= 0;
    }

    public function getLines(): Collection { return $this->lines; }

    public function newLine(): InvoiceLine
    {
        $line = new InvoiceLine();
        $line->invoice = $this;

        return $line;
    }

    public function isDraft(): bool { return $this->status === InvoiceStatus::Draft; }
    public function isPaid(): bool { return $this->paidAt !== null; }
    public function isCreditNote(): bool { return $this->type === DocumentType::CreditNote; }

    /** Una fattura emessa si può ancora correggere solo finché SDI non l'ha presa in carico (o l'ha scartata). */
    public function isEditable(): bool
    {
        return $this->isDraft() || $this->sdiStatus === SdiStatus::Rejected;
    }

    public function isOverdue(): bool
    {
        return !$this->isDraft() && !$this->isPaid() && !$this->isCreditNote()
            && $this->dueDate !== null && $this->dueDate < new \DateTimeImmutable('today');
    }

    /** Cliente come stampato sul documento: i dati congelati, o quelli attuali per una bozza. */
    public function billTo(): array
    {
        return $this->customerSnapshot ?? $this->customer?->snapshot() ?? [];
    }
}
