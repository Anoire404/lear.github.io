<?php

namespace App\Repository;

use App\Entity\RoutingStep;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class RoutingStepRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoutingStep::class);
    }

    /** Retourne tous les steps groupés par rootMaterial */
    public function findGroupedByRoot(): array
    {
        $steps = $this->findAll();
        $grouped = [];
        foreach ($steps as $step) {
            $grouped[$step->getRootMaterial()][] = $step;
        }
        return $grouped;
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
    }
}
