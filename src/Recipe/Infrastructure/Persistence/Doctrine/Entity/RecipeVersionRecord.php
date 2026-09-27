<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recipe_version')]
#[ORM\UniqueConstraint(name: 'uniq_recipe_version_number', columns: ['recipe_id', 'version_number'])]
final class RecipeVersionRecord
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: RecipeRecord::class, inversedBy: 'versions')]
    #[ORM\JoinColumn(name: 'recipe_id', nullable: false, onDelete: 'CASCADE')]
    private RecipeRecord $recipe;

    #[ORM\Column(name: 'version_number', type: 'integer')]
    private int $versionNumber;

    #[ORM\Column(type: 'string', length: 24)]
    private string $status;

    #[ORM\Column(type: 'string', length: 180)]
    private string $title;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description;

    #[ORM\Column(name: 'prep_minutes', type: 'integer', nullable: true)]
    private ?int $prepMinutes;

    #[ORM\Column(name: 'cook_minutes', type: 'integer', nullable: true)]
    private ?int $cookMinutes;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $servings;

    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $difficulty;

    /** @var list<RecipeIngredientRecord> */
    #[ORM\OneToMany(mappedBy: 'version', targetEntity: RecipeIngredientRecord::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private array $ingredients = [];

    /** @var list<RecipeStepRecord> */
    #[ORM\OneToMany(mappedBy: 'version', targetEntity: RecipeStepRecord::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private array $steps = [];

    public function __construct(
        string $id,
        int $versionNumber,
        string $status,
        string $title,
        ?string $description,
        ?int $prepMinutes,
        ?int $cookMinutes,
        ?int $servings,
        ?string $difficulty,
    ) {
        $this->id = $id;
        $this->versionNumber = $versionNumber;
        $this->status = $status;
        $this->title = $title;
        $this->description = $description;
        $this->prepMinutes = $prepMinutes;
        $this->cookMinutes = $cookMinutes;
        $this->servings = $servings;
        $this->difficulty = $difficulty;
    }

    public function attachToRecipe(RecipeRecord $recipe): void { $this->recipe = $recipe; }
    public function detach(): void {}

    public function id(): string { return $this->id; }
    public function versionNumber(): int { return $this->versionNumber; }
    public function status(): string { return $this->status; }
    public function title(): string { return $this->title; }
    public function description(): ?string { return $this->description; }
    public function prepMinutes(): ?int { return $this->prepMinutes; }
    public function cookMinutes(): ?int { return $this->cookMinutes; }
    public function servings(): ?int { return $this->servings; }
    public function difficulty(): ?string { return $this->difficulty; }

    /** @param list<RecipeIngredientRecord> $ingredients */
    public function replaceIngredients(array $ingredients): void
    {
        $this->ingredients = $ingredients;
        foreach ($ingredients as $ingredient) {
            $ingredient->attachToVersion($this);
        }
    }

    /** @param list<RecipeStepRecord> $steps */
    public function replaceSteps(array $steps): void
    {
        $this->steps = $steps;
        foreach ($steps as $step) {
            $step->attachToVersion($this);
        }
    }

    /** @return list<RecipeIngredientRecord> */
    public function ingredients(): array { return $this->ingredients; }

    /** @return list<RecipeStepRecord> */
    public function steps(): array { return $this->steps; }
}
