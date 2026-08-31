<?php

namespace App\Entity;

use App\Repository\EdiLineRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EdiLineRepository::class)]
#[ORM\Table(name: 'edi_line')]
#[ORM\Index(columns: ['root_material'], name: 'idx_edi_root')]
class EdiLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $rootMaterial = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $projectName = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $customerName = null;

    #[ORM\Column]
    private int $backlog = 0;

    #[ORM\Column]
    private \DateTimeImmutable $importedAt;

    #[ORM\OneToMany(mappedBy: 'ediLine', targetEntity: EdiWeeklyQuantity::class, cascade: ['persist', 'remove'])]
    private Collection $weeklyQuantities;

    public function __construct()
    {
        $this->importedAt       = new \DateTimeImmutable();
        $this->weeklyQuantities = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getRootMaterial(): string { return $this->rootMaterial; }
    public function setRootMaterial(string $v): static { $this->rootMaterial = $v; return $this; }

    public function getProjectName(): ?string { return $this->projectName; }
    public function setProjectName(?string $v): static { $this->projectName = $v; return $this; }

    public function getCustomerName(): ?string { return $this->customerName; }
    public function setCustomerName(?string $v): static { $this->customerName = $v; return $this; }

    public function getBacklog(): int { return $this->backlog; }
    public function setBacklog(int $v): static { $this->backlog = $v; return $this; }

    public function getImportedAt(): \DateTimeImmutable { return $this->importedAt; }
    public function setImportedAt(\DateTimeImmutable $v): static { $this->importedAt = $v; return $this; }

    /** @return Collection<int, EdiWeeklyQuantity> */
    public function getWeeklyQuantities(): Collection { return $this->weeklyQuantities; }

    public function addWeeklyQuantity(EdiWeeklyQuantity $wq): static
    {
        if (!$this->weeklyQuantities->contains($wq)) {
            $this->weeklyQuantities->add($wq);
            $wq->setEdiLine($this);
        }
        return $this;
    }
}
