<?php

namespace App\Service;

use App\Entity\Counter;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Assegna i progressivi annuali. Va chiamato dentro una transazione, così due utenti non prendono lo stesso numero. */
class Numbering
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function counter(string $type, int $year): Counter
    {
        $repo = $this->em->getRepository(Counter::class);
        $counter = $repo->findOneBy(['type' => $type, 'year' => $year]);
        if ($counter === null) {
            $counter = new Counter($type, $year);
            $this->em->persist($counter);
            $this->em->flush();
        }

        return $counter;
    }

    public function next(string $type, int $year): int
    {
        $counter = $this->counter($type, $year);
        $this->em->lock($counter, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($counter);

        return $counter->next();
    }
}
