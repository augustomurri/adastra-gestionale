<?php

namespace App\Entity;

use App\Enum\VaultCategory;
use Doctrine\ORM\Mapping as ORM;

/** Un accesso custodito in cassaforte. Password e note sono salvate solo cifrate. */
#[ORM\Entity]
class VaultEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** Identificativo casuale legato al testo cifrato: impedisce di spostare una password cifrata su un'altra riga. */
    #[ORM\Column(length: 32, unique: true)]
    public string $uid;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Customer $customer;

    #[ORM\Column(enumType: VaultCategory::class, length: 12)]
    public VaultCategory $category = VaultCategory::Other;

    #[ORM\Column(length: 160)]
    public string $title = '';

    #[ORM\Column(length: 300, nullable: true)]
    public ?string $url = null;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $username = null;

    #[ORM\Column(type: 'text')]
    public string $secretCipher = '';

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $notesCipher = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column]
    public \DateTimeImmutable $updatedAt;

    public function __construct(Customer $customer)
    {
        $this->customer = $customer;
        $this->uid = bin2hex(random_bytes(16));
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
}
