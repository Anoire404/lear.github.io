<?php

namespace App\Repository;

use App\Entity\ImportSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ImportSession>
 */
class ImportSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ImportSession::class);
    }

    /** Retourne les 10 dernières sessions avec leurs fichiers */
    public function findRecentWithFiles(int $limit = 10): array
    {
        return $this->createQueryBuilder('s')
            ->leftJoin('s.excelFiles', 'f')
            ->addSelect('f')
            ->orderBy('s.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
