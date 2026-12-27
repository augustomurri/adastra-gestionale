<?php

namespace App\Entity;

use App\Enum\CustomerType;
use App\Repository\CustomerRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: CustomerRepository::class)]
#[ORM\Index(columns: ['name'])]
class Customer
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(enumType: CustomerType::class, length: 10)]
    public CustomerType $type = CustomerType::Company;

    /** Ragione sociale, oppure "Cognome Nome" per un privato. */
    #[ORM\Column(length: 200)]
    #[Assert\NotBlank(message: 'Indica la denominazione.')]
    public string $name = '';

    #[ORM\Column(length: 2)]
    #[Assert\Country]
    public string $country = 'IT';

    #[ORM\Column(length: 28, nullable: true)]
    public ?string $vatNumber = null;

    #[ORM\Column(length: 16, nullable: true)]
    public ?string $taxCode = null;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $address = null;

    #[ORM\Column(length: 10, nullable: true)]
    public ?string $postalCode = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $city = null;

    #[ORM\Column(length: 2, nullable: true)]
    public ?string $province = null;

    /** Codice destinatario SDI (7 caratteri) o codice univoco ufficio IPA (6 caratteri) per la PA. */
    #[ORM\Column(length: 7, nullable: true)]
    public ?string $sdiCode = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email]
    public ?string $pec = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email]
    public ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $contactName = null;

    /** Scissione dei pagamenti (enti pubblici e società controllate): l'IVA la versa il cliente. */
    #[ORM\Column]
    public bool $splitPayment = false;

    /** Giorni di pagamento concordati; vuoto = valore predefinito dell'azienda. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Assert\Range(min: 0, max: 365)]
    public ?int $paymentDays = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $notes = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function normalize(): void
    {
        foreach (['vatNumber', 'taxCode', 'sdiCode', 'province'] as $f) {
            $v = $this->$f === null ? '' : strtoupper(preg_replace('/\s+/', '', $this->$f));
            $this->$f = $v === '' ? null : $v;
        }
        if ($this->country === 'IT' && $this->vatNumber !== null) {
            $this->vatNumber = preg_replace('/^IT/', '', $this->vatNumber);
        }
        foreach (['pec', 'email'] as $f) {
            $v = $this->$f === null ? '' : mb_strtolower(trim($this->$f));
            $this->$f = $v === '' ? null : $v;
        }
        $this->name = trim($this->name);
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        $this->normalize();
        if ($this->country === 'IT') {
            if ($this->vatNumber !== null && !preg_match('/^\d{11}$/', $this->vatNumber)) {
                $context->buildViolation('La partita IVA italiana ha 11 cifre.')->atPath('vatNumber')->addViolation();
            }
            if ($this->taxCode !== null && !preg_match('/^(\d{11}|[A-Z0-9]{16})$/', $this->taxCode)) {
                $context->buildViolation('Il codice fiscale ha 16 caratteri (o 11 cifre per le società).')->atPath('taxCode')->addViolation();
            }
            if ($this->postalCode !== null && !preg_match('/^\d{5}$/', $this->postalCode)) {
                $context->buildViolation('Il CAP ha 5 cifre.')->atPath('postalCode')->addViolation();
            }
            if ($this->province !== null && !preg_match('/^[A-Z]{2}$/', $this->province)) {
                $context->buildViolation('Sigla della provincia, due lettere.')->atPath('province')->addViolation();
            }
        }
        if ($this->sdiCode !== null) {
            $len = $this->type === CustomerType::PublicAdministration ? 6 : 7;
            if (!preg_match('/^[A-Z0-9]{'.$len.'}$/', $this->sdiCode)) {
                $context->buildViolation($len === 6 ? 'Il codice univoco ufficio della PA ha 6 caratteri.' : 'Il codice destinatario ha 7 caratteri.')->atPath('sdiCode')->addViolation();
            }
        }
    }

    /**
     * Cosa manca per poter emettere una fattura elettronica a questo cliente.
     *
     * @return string[]
     */
    public function invoicingProblems(): array
    {
        $p = [];
        if ($this->vatNumber === null && $this->taxCode === null) {
            $p[] = 'partita IVA o codice fiscale';
        }
        foreach (['address' => 'indirizzo', 'postalCode' => 'CAP', 'city' => 'comune'] as $f => $label) {
            if ($this->$f === null || $this->$f === '') {
                $p[] = $label;
            }
        }
        if ($this->country === 'IT' && $this->province === null) {
            $p[] = 'provincia';
        }
        if ($this->type === CustomerType::PublicAdministration && $this->sdiCode === null) {
            $p[] = 'codice univoco ufficio';
        }

        return $p;
    }

    /** Dati congelati sulla fattura al momento dell'emissione. */
    public function snapshot(): array
    {
        return [
            'type' => $this->type->value,
            'name' => $this->name,
            'country' => $this->country,
            'vatNumber' => $this->vatNumber,
            'taxCode' => $this->taxCode,
            'address' => $this->address,
            'postalCode' => $this->postalCode,
            'city' => $this->city,
            'province' => $this->province,
            'sdiCode' => $this->sdiCode,
            'pec' => $this->pec,
        ];
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
