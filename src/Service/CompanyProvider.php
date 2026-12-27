<?php

namespace App\Service;

use App\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;

class CompanyProvider
{
    private ?Company $company = null;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function get(): Company
    {
        return $this->company ??= $this->em->getRepository(Company::class)->findOneBy([]) ?? new Company();
    }
}
