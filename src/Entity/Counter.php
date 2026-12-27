<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Ultimo numero assegnato per tipo di documento e anno (numerazione senza buchi). */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['type', 'year'])]
class Counter
{
    public const INVOICE = 'fattura';
    public const QUOTE = 'preventivo';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'last_number')]
    private int $last = 0;

    public function __construct(
        #[ORM\Column(length: 20)] private string $type,
        #[ORM\Column(type: 'smallint')] private int $year,
    ) {
    }

    public function getType(): string { return $this->type; }
    public function getYear(): int { return $this->year; }
    public function getLast(): int { return $this->last; }
    public function setLast(int $last): static { $this->last = max(0, $last); return $this; }
    public function next(): int { return ++$this->last; }
}
