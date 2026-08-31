<?php

namespace App\Repository;

use App\Entity\EdiWeeklyQuantity;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class EdiWeeklyQuantityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EdiWeeklyQuantity::class);
    }
}
