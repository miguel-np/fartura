<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recipe_step')]
final class RecipeStepRecord
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: RecipeVersionRecord::class, inversedBy: 'steps')]
    #[ORM\JoinColumn(name: 'version_id', nullable: false, onDelete: 'CASCADE')]
    private RecipeVersionRecord $version;

    #[ORM\Column(type: 'smallint')]
    private int $position;

    #[ORM\Column(type: 'text')]
    private string $instruction;

    #[ORM\Column(name: 'duration_seconds', type: 'integer', nullable: true)]
    private ?int $durationSeconds;

    #[ORM\Column(name: 'temperature_celsius', type: 'integer', nullable: true)]
    private ?int $temperatureCelsius;

    public function __construct(
        string $id,
        int $position,
        string $instruction,
        ?int $durationSeconds,
        ?int $temperatureCelsius,
    ) {
        $this->id = $id;
        $this->position = $position;
        $this->instruction = $instruction;
        $this->durationSeconds = $durationSeconds;
        $this->temperatureCelsius = $temperatureCelsius;
    }

    public function attachToVersion(RecipeVersionRecord $version): void { $this->version = $version; }

    public function position(): int { return $this->position; }
    public function instruction(): string { return $this->instruction; }
    public function durationSeconds(): ?int { return $this->durationSeconds; }
    public function temperatureCelsius(): ?int { return $this->temperatureCelsius; }
}
