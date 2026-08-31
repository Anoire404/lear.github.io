<?php

namespace App\Entity;

use App\Repository\EdiWeeklyQuantityRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EdiWeeklyQuantityRepository::class)]
#[ORM\Table(name: 'edi_weekly_quantity')]
class EdiWeeklyQuantity
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'weeklyQuantities')]
    #[ORM\JoinColumn(nullable: false)]
    private EdiLine $ediLine;

    #[ORM\Column]
    private int $week = 0;       // ex: 202630

    #[ORM\Column]
    private int $quantity = 0;

    public function getId(): ?int { return $this->id; }

    public function getEdiLine(): EdiLine { return $this->ediLine; }
    public function setEdiLine(EdiLine $v): static { $this->ediLine = $v; return $this; }

    public function getWeek(): int { return $this->week; }
    public function setWeek(int $v): static { $this->week = $v; return $this; }

    public function getQuantity(): int { return $this->quantity; }
    public function setQuantity(int $v): static { $this->quantity = $v; return $this; }
}
