<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class ExpenseCategory
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80, unique: true)]
    public string $name = '';

    #[ORM\Column]
    public bool $active = true;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int { return $this->id; }
}
