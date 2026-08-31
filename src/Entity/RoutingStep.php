<?php

namespace App\Entity;

use App\Repository\RoutingStepRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RoutingStepRepository::class)]
#[ORM\Table(name: 'routing_step')]
#[ORM\Index(columns: ['root_material'], name: 'idx_root_material')]
class RoutingStep
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $materialCode = '';   // ex: 1000863018/S11Q

    #[ORM\Column(length: 100)]
    private string $rootMaterial = '';   // ex: 1000863018/S11 (calculé)

    #[ORM\Column(length: 20)]
    private string $opAc = '';           // 0010, 0020...

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $operationText = null;

    #[ORM\Column]
    private int $nbEmployees = 1;

    #[ORM\Column(type: 'float')]
    private float $pph = 0;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $shortText = null;   // "Sewing (Plant 01)"

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $workCtr = null;     // SHB-SE01

    #[ORM\Column(options: ['default' => 1])]
    private int $nbMachines = 1;         // N of machines (from Summary Hall 1)

    #[ORM\Column]
    private \DateTimeImmutable $importedAt;

    public function __construct()
    {
        $this->importedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getMaterialCode(): string { return $this->materialCode; }
    public function setMaterialCode(string $v): static { $this->materialCode = $v; return $this; }

    public function getRootMaterial(): string { return $this->rootMaterial; }
    public function setRootMaterial(string $v): static { $this->rootMaterial = $v; return $this; }

    public function getOpAc(): string { return $this->opAc; }
    public function setOpAc(string $v): static { $this->opAc = $v; return $this; }

    public function getOperationText(): ?string { return $this->operationText; }
    public function setOperationText(?string $v): static { $this->operationText = $v; return $this; }

    public function getNbEmployees(): int { return $this->nbEmployees; }
    public function setNbEmployees(int $v): static { $this->nbEmployees = $v; return $this; }

    public function getPph(): float { return $this->pph; }
    public function setPph(float $v): static { $this->pph = $v; return $this; }

    public function getShortText(): ?string { return $this->shortText; }
    public function setShortText(?string $v): static { $this->shortText = $v; return $this; }

    public function getWorkCtr(): ?string { return $this->workCtr; }
    public function setWorkCtr(?string $v): static { $this->workCtr = $v; return $this; }

    public function getNbMachines(): int { return $this->nbMachines; }
    public function setNbMachines(int $v): static { $this->nbMachines = max(1, $v); return $this; }

    public function getImportedAt(): \DateTimeImmutable { return $this->importedAt; }
    public function setImportedAt(\DateTimeImmutable $v): static { $this->importedAt = $v; return $this; }
}
