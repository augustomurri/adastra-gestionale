<?php

namespace App\Entity;

use App\Enum\PaymentMethod;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/** Dati dell'azienda che emette i documenti (una sola riga). */
#[ORM\Entity]
class Company
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200)]
    #[Assert\NotBlank]
    public string $name = '';

    #[ORM\Column(length: 11)]
    #[Assert\NotBlank, Assert\Regex('/^\d{11}$/', message: 'La partita IVA ha 11 cifre.')]
    public string $vatNumber = '';

    #[ORM\Column(length: 16)]
    #[Assert\NotBlank, Assert\Regex('/^(\d{11}|[A-Z0-9]{16})$/', message: 'Codice fiscale non valido.')]
    public string $taxCode = '';

    /** Regime fiscale FatturaPA: RF01 ordinario, RF19 forfettario... */
    #[ORM\Column(length: 4)]
    #[Assert\Regex('/^RF\d{2}$/')]
    public string $taxRegime = 'RF01';

    #[ORM\Column(length: 200)]
    #[Assert\NotBlank]
    public string $address = '';

    #[ORM\Column(length: 5)]
    #[Assert\NotBlank, Assert\Regex('/^\d{5}$/', message: 'Il CAP ha 5 cifre.')]
    public string $postalCode = '';

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    public string $city = '';

    #[ORM\Column(length: 2)]
    #[Assert\NotBlank, Assert\Regex('/^[A-Z]{2}$/', message: 'Sigla della provincia, due lettere.')]
    public string $province = '';

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $operationalAddress = null;

    /** Sigla della provincia dell'ufficio del registro imprese (REA). */
    #[ORM\Column(length: 2, nullable: true)]
    #[Assert\Regex('/^[A-Z]{2}$/')]
    public ?string $reaOffice = null;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $reaNumber = null;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 2, nullable: true)]
    #[Assert\PositiveOrZero]
    public ?string $shareCapital = null;

    /** Socio unico (SU) o più soci (SM): richiesto nel blocco REA delle società. */
    #[ORM\Column]
    public bool $singleShareholder = false;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email]
    public ?string $email = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email]
    public ?string $pec = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $website = null;

    #[ORM\Column(length: 34, nullable: true)]
    #[Assert\Iban]
    public ?string $iban = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $bankName = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    #[Assert\Range(min: 0, max: 100)]
    public string $defaultVatRate = '22.00';

    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 0, max: 365)]
    public int $defaultPaymentDays = 30;

    #[ORM\Column(enumType: PaymentMethod::class, length: 4)]
    public PaymentMethod $defaultPaymentMethod = PaymentMethod::BankTransfer;

    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 1, max: 365)]
    public int $quoteValidityDays = 30;

    /** Condizioni stampate in fondo a ogni preventivo nuovo. */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $quoteTerms = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $invoiceNotes = null;

    /** Server SMTP per la posta in uscita. Se manca l'host, si usa la posta del server (MAILER_DSN). */
    #[ORM\Column(length: 190, nullable: true)]
    public ?string $smtpHost = null;

    #[ORM\Column(nullable: true)]
    public ?int $smtpPort = null;

    /** ssl (porta 465), tls (STARTTLS, porta 587) oppure none */
    #[ORM\Column(length: 4, nullable: true)]
    public ?string $smtpEncryption = null;

    #[ORM\Column(length: 190, nullable: true)]
    public ?string $smtpUsername = null;

    /** Cifrata con la chiave della cassaforte. */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $smtpPassword = null;

    #[ORM\Column(length: 190, nullable: true)]
    public ?string $smtpFromEmail = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $smtpFromName = null;

    public function hasSmtp(): bool { return (string) $this->smtpHost !== ''; }

    public function getId(): ?int { return $this->id; }

    public function isComplete(): bool
    {
        return $this->name !== '' && $this->vatNumber !== '' && $this->address !== '';
    }

    public function fullAddress(): string
    {
        return sprintf('%s, %s %s (%s)', $this->address, $this->postalCode, $this->city, $this->province);
    }
}
