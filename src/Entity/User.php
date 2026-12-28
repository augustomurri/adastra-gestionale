<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[UniqueEntity('email', message: 'Esiste già un utente con questa email.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank, Assert\Email]
    private string $email = '';

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    private string $name = '';

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column]
    private bool $active = true;

    /** Se valorizzato, l'utente è un cliente e vede solo la propria area riservata. */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Customer $customer = null;

    /** Fino a quando questo utente ha già visto gli avvisi della campanella. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $notificationsSeenAt = null;

    /** Segreto della verifica in due passaggi, cifrato. Null = non attiva. */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $totpSecret = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $totpEnabledAt = null;

    /** Ultimo passo temporale accettato: lo stesso codice non vale due volte. */
    #[ORM\Column(nullable: true)]
    public ?int $totpLastStep = null;

    /** Impronte dei codici di riserva non ancora usati. */
    #[ORM\Column(type: 'json')]
    public array $totpRecoveryCodes = [];

    /** Quando l'utente ha risposto «non ora» all'invito ad attivare la verifica in due passaggi. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $totpInviteDismissedAt = null;

    public function hasTotp(): bool { return $this->totpSecret !== null; }

    /** L'invito torna dopo 30 giorni dal «non ora». */
    public function showTotpInvite(): bool
    {
        return !$this->hasTotp() && ($this->totpInviteDismissedAt === null || $this->totpInviteDismissedAt < new \DateTimeImmutable('-30 days'));
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $email): static { $this->email = mb_strtolower(trim($email)); return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = trim($name); return $this; }
    public function getPassword(): string { return $this->password; }
    public function setPassword(string $password): static { $this->password = $password; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }

    public function getUserIdentifier(): string { return $this->email; }
    public function getCustomer(): ?Customer { return $this->customer; }
    public function setCustomer(?Customer $customer): static { $this->customer = $customer; return $this; }
    public function isStaff(): bool { return $this->customer === null; }

    public function getRoles(): array { return ['ROLE_USER', $this->customer === null ? 'ROLE_STAFF' : 'ROLE_CUSTOMER']; }
    public function eraseCredentials(): void {}
}
