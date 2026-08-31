<?php

namespace App\Entity;

use App\Repository\ExcelFileRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * ExcelFile - Un fichier Excel uploadé lié à une session
 */
#[ORM\Entity(repositoryClass: ExcelFileRepository::class)]
#[ORM\Table(name: 'excel_file')]
class ExcelFile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 255)]
    private string $originalName; // Nom original du fichier

    #[ORM\Column(type: 'string', length: 255)]
    private string $storedName; // Nom stocké sur le disque

    #[ORM\Column(type: 'integer')]
    private int $fileSize; // Taille en octets

    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $fileIndex = 1; // 1 = fichier 1, 2 = fichier 2

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $rowCount = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $columnCount = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $columns = null; // Liste des colonnes

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $stats = null; // Statistiques calculées

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $uploadedAt;

    #[ORM\ManyToOne(targetEntity: ImportSession::class, inversedBy: 'excelFiles')]
    #[ORM\JoinColumn(nullable: false)]
    private ?ImportSession $session = null;

    public function __construct()
    {
        $this->uploadedAt = new \DateTimeImmutable();
    }

    // ── Getters / Setters ────────────────────────────────────────────────────

    public function getId(): ?int { return $this->id; }

    public function getOriginalName(): string { return $this->originalName; }
    public function setOriginalName(string $name): static { $this->originalName = $name; return $this; }

    public function getStoredName(): string { return $this->storedName; }
    public function setStoredName(string $name): static { $this->storedName = $name; return $this; }

    public function getFileSize(): int { return $this->fileSize; }
    public function setFileSize(int $size): static { $this->fileSize = $size; return $this; }

    public function getFileIndex(): int { return $this->fileIndex; }
    public function setFileIndex(int $index): static { $this->fileIndex = $index; return $this; }

    public function getRowCount(): ?int { return $this->rowCount; }
    public function setRowCount(?int $count): static { $this->rowCount = $count; return $this; }

    public function getColumnCount(): ?int { return $this->columnCount; }
    public function setColumnCount(?int $count): static { $this->columnCount = $count; return $this; }

    public function getColumns(): ?array { return $this->columns; }
    public function setColumns(?array $cols): static { $this->columns = $cols; return $this; }

    public function getStats(): ?array { return $this->stats; }
    public function setStats(?array $stats): static { $this->stats = $stats; return $this; }

    public function getUploadedAt(): \DateTimeImmutable { return $this->uploadedAt; }

    public function getSession(): ?ImportSession { return $this->session; }
    public function setSession(?ImportSession $session): static { $this->session = $session; return $this; }

    /** Retourne la taille formatée (Ko / Mo) */
    public function getFileSizeFormatted(): string
    {
        if ($this->fileSize < 1024) return $this->fileSize . ' o';
        if ($this->fileSize < 1024 * 1024) return round($this->fileSize / 1024, 1) . ' Ko';
        return round($this->fileSize / (1024 * 1024), 1) . ' Mo';
    }
}
