<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Voce del listino: un servizio preimpostato da inserire nelle righe di preventivi e fatture. */
#[ORM\Entity]
class Service
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** Nome breve, mostrato nell'elenco di scelta. */
    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $category = null;

    /** Testo che finisce nella riga del documento. */
    #[ORM\Column(length: 1000)]
    public string $description = '';

    #[ORM\Column(length: 10, nullable: true)]
    public ?string $unit = null;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $unitPrice = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    public string $vatRate = '22.00';

    #[ORM\Column]
    public bool $active = true;

    public function getId(): ?int { return $this->id; }
}
