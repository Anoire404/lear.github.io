<?php

namespace App\Repository;

use App\Entity\EdiRaw;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class EdiRawRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EdiRaw::class);
    }

    /**
     * Retourne le nombre d'articles dans la table edi.
     * Utilise SQL natif car la structure est dynamique.
     */
    public function countAll(): int
    {
        try {
            $conn = $this->getEntityManager()->getConnection();
            return (int)$conn->fetchOne('SELECT COUNT(*) FROM edi');
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Retourne le nombre d'articles distincts.
     */
    public function countMaterials(): int
    {
        try {
            $conn = $this->getEntityManager()->getConnection();
            return (int)$conn->fetchOne('SELECT COUNT(DISTINCT material) FROM edi');
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Retourne les numéros de semaines disponibles dans la table edi.
     */
    public function findAllWeeks(): array
    {
        try {
            $conn    = $this->getEntityManager()->getConnection();
            $columns = $conn->fetchAllAssociative(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'edi'
                 AND COLUMN_NAME REGEXP '^w[0-9]{6}$'
                 ORDER BY COLUMN_NAME"
            );
            return array_map(fn($c) => (int)substr($c['COLUMN_NAME'], 1), $columns);
        } catch (\Throwable) {
            return [];
        }
    }
}
