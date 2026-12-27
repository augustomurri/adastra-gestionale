<?php

namespace App\Entity;

use App\Enum\VatNature;
use App\Util\Money;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\MappedSuperclass]
abstract class AbstractLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    protected ?int $id = null;

    #[ORM\Column(type: 'smallint')]
    public int $position = 0;

    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank(message: 'Ogni riga deve avere una descrizione.')]
    #[Assert\Length(max: 1000, maxMessage: 'La descrizione di una riga non può superare 1000 caratteri.')]
    public string $description = '';

    #[ORM\Column(type: 'decimal', precision: 12, scale: 3)]
    public string $quantity = '1.000';

    /** Unità di misura (ore, m, giorni, a corpo...). */
    #[ORM\Column(length: 10, nullable: true)]
    public ?string $unit = null;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $unitPrice = '0.0000';

    /** Sconto percentuale. */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    #[Assert\Range(min: 0, max: 100, notInRangeMessage: 'Lo sconto va da 0 a 100.')]
    public string $discount = '0.00';

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    #[Assert\Range(min: 0, max: 100, notInRangeMessage: 'L\'aliquota IVA va da 0 a 100.')]
    public string $vatRate = '22.00';

    #[ORM\Column(enumType: VatNature::class, length: 5, nullable: true)]
    public ?VatNature $nature = null;

    public function getId(): ?int { return $this->id; }

    /** Imponibile della riga, arrotondato al centesimo. */
    public function net(): string
    {
        $gross = bcmul($this->quantity, $this->unitPrice, 8);
        $factor = bcsub('1', bcdiv($this->discount, '100', 6), 6);

        return Money::round(bcmul($gross, $factor, 8));
    }

    #[Assert\Callback]
    public function validateNature(ExecutionContextInterface $context): void
    {
        if (bccomp($this->vatRate, '0', 2) === 0 && $this->nature === null) {
            $context->buildViolation('Per una riga con IVA 0% indica la natura dell\'operazione.')->atPath('nature')->addViolation();
        }
        if (bccomp($this->vatRate, '0', 2) > 0) {
            $this->nature = null;
        }
    }

    public function copyFrom(self $other): static
    {
        foreach (['position', 'description', 'quantity', 'unit', 'unitPrice', 'discount', 'vatRate', 'nature'] as $f) {
            $this->$f = $other->$f;
        }

        return $this;
    }
}
