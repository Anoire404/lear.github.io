<?php

namespace App\Repository;

use App\Entity\EdiLine;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class EdiLineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EdiLine::class);
    }

    public function findAllWithQuantities(): array
    {
        return $this->createQueryBuilder('e')
            ->leftJoin('e.weeklyQuantities', 'w')
            ->addSelect('w')
            ->orderBy('e.rootMaterial', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
    }
}
