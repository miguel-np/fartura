<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recipe_ingredient')]
#[ORM\UniqueConstraint(name: 'uniq_recipe_ingredient_position', columns: ['version_id', 'position'])]
final class RecipeIngredientRecord
{
    #[ORM\ManyToOne(targetEntity: RecipeVersionRecord::class, inversedBy: 'ingredients')]
    #[ORM\JoinColumn(name: 'version_id', nullable: false, onDelete: 'CASCADE')]
    private RecipeVersionRecord $version;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid', length: 36)]
        private string $id,
        #[ORM\Column(name: 'ingredient_reference', type: 'string', length: 180)]
        private string $ingredientReference,
        #[ORM\Column(type: 'decimal', precision: 12, scale: 3, nullable: true)]
        private ?string $quantity,
        #[ORM\Column(type: 'string', length: 40)]
        private string $unit,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $preparation,
        #[ORM\Column(type: 'smallint')]
        private int $position,
        #[ORM\Column(type: 'boolean')]
        private bool $optional,
    ) {}

    public function attachToVersion(RecipeVersionRecord $version): void
    {
        $this->version = $version;
    }

    public function update(
        string $ingredientReference,
        ?string $quantity,
        string $unit,
        ?string $preparation,
        bool $optional,
    ): void {
        $this->ingredientReference = $ingredientReference;
        $this->quantity = $quantity;
        $this->unit = $unit;
        $this->preparation = $preparation;
        $this->optional = $optional;
    }

    public function position(): int
    {
        return $this->position;
    }
    public function ingredientReference(): string
    {
        return $this->ingredientReference;
    }
    public function quantity(): ?string
    {
        return $this->quantity;
    }
    public function unit(): string
    {
        return $this->unit;
    }
    public function preparation(): ?string
    {
        return $this->preparation;
    }
    public function optional(): bool
    {
        return $this->optional;
    }
}
