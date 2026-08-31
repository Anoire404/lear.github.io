<?php

namespace App\Entity;

use App\Repository\ImportSessionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * ImportSession - Une session d'analyse (2 fichiers Excel + résultat IA)
 */
#[ORM\Entity(repositoryClass: ImportSessionRepository::class)]
#[ORM\Table(name: 'import_session')]
#[ORM\HasLifecycleCallbacks]
class ImportSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 50)]
    private string $status = 'pending'; // pending | processing | done | error

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $analysisResult = null; // JSON complet retourné par Gemini

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $analyzedAt = null;

    #[ORM\OneToMany(mappedBy: 'session', targetEntity: ExcelFile::class, cascade: ['persist', 'remove'])]
    private Collection $excelFiles;

    public function __construct()
    {
        $this->excelFiles = new ArrayCollection();
        $this->createdAt  = new \DateTimeImmutable();
    }

    // ── Lifecycle ────────────────────────────────────────────────────────────

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    // ── Getters / Setters ────────────────────────────────────────────────────

    public function getId(): ?int { return $this->id; }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function getSummary(): ?string { return $this->summary; }
    public function setSummary(?string $summary): static { $this->summary = $summary; return $this; }

    public function getAnalysisResult(): ?array { return $this->analysisResult; }
    public function setAnalysisResult(?array $result): static { $this->analysisResult = $result; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getAnalyzedAt(): ?\DateTimeImmutable { return $this->analyzedAt; }
    public function setAnalyzedAt(?\DateTimeImmutable $dt): static { $this->analyzedAt = $dt; return $this; }

    /** @return Collection<int, ExcelFile> */
    public function getExcelFiles(): Collection { return $this->excelFiles; }

    public function addExcelFile(ExcelFile $file): static
    {
        if (!$this->excelFiles->contains($file)) {
            $this->excelFiles->add($file);
            $file->setSession($this);
        }
        return $this;
    }

    public function removeExcelFile(ExcelFile $file): static
    {
        if ($this->excelFiles->removeElement($file)) {
            if ($file->getSession() === $this) {
                $file->setSession(null);
            }
        }
        return $this;
    }
}
