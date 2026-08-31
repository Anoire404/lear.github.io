<?php

namespace App\Entity;

use App\Repository\EdiRawRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Table `edi` — structure pivot dynamique.
 *
 * Colonnes : id | material | w202630 | w202631 | ... | w202642
 *
 * La table est recrée à chaque import avec les colonnes semaines
 * exactement comme dans le fichier Excel EDI.
 * Cette entité Doctrine ne mappe que les colonnes fixes (id, material).
 * Les colonnes semaines sont gérées via SQL natif.
 */
#[ORM\Entity(repositoryClass: EdiRawRepository::class)]
#[ORM\Table(name: 'edi')]
class EdiRaw
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** Code matériau exact (ex: 1000863018/S11) */
    #[ORM\Column(length: 100, unique: true)]
    private string $material = '';

    public function getId(): ?int { return $this->id; }

    public function getMaterial(): string { return $this->material; }
    public function setMaterial(string $v): static { $this->material = $v; return $this; }
}
