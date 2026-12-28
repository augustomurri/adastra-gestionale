<?php

namespace App\Service;

use App\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

class CompanyProvider implements ResetInterface
{
    private ?Company $company = null;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function get(): Company
    {
        return $this->company ??= $this->em->getRepository(Company::class)->findOneBy([]) ?? new Company();
    }

    /** Tra una richiesta e l'altra Doctrine si azzera: l'oggetto tenuto in memoria non sarebbe più quello gestito. */
    public function reset(): void
    {
        $this->company = null;
    }
}
