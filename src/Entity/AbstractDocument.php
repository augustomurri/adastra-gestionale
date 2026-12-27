<?php

namespace App\Entity;

use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\MappedSuperclass]
#[ORM\HasLifecycleCallbacks]
abstract class AbstractDocument
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    protected ?int $id = null;

    /** Progressivo nell'anno; vuoto finché il documento non è numerato. */
    #[ORM\Column(nullable: true)]
    public ?int $number = null;

    #[ORM\Column(type: 'smallint')]
    public int $year;

    #[ORM\Column(type: 'date_immutable')]
    #[Assert\NotNull(message: 'Indica la data.')]
    public ?\DateTimeImmutable $date;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull(message: 'Scegli il cliente.')]
    public ?Customer $customer = null;

    #[ORM\Column(length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    public ?string $subject = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 2)]
    public string $netTotal = '0.00';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 2)]
    public string $vatTotal = '0.00';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 2)]
    public string $grossTotal = '0.00';

    #[ORM\Column]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column]
    protected \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->date = new \DateTimeImmutable('today');
        $this->year = (int) $this->date->format('Y');
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** @return Collection<int, AbstractLine> */
    abstract public function getLines(): Collection;

    abstract public function newLine(): AbstractLine;

    public function addLine(AbstractLine $line): void
    {
        $line->position = $this->getLines()->count() + 1;
        $this->getLines()->add($line);
    }

    /** "12/2026", oppure "bozza" se non ancora numerato. */
    public function label(): string
    {
        return $this->number === null ? 'bozza' : $this->number.'/'.$this->year;
    }
}
