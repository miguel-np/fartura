<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recipe_version')]
#[ORM\UniqueConstraint(name: 'uniq_recipe_version_number', columns: ['recipe_id', 'version_number'])]
final class RecipeVersionRecord
{
    /** @var Collection<int, RecipeIngredientRecord> */
    #[ORM\OneToMany(mappedBy: 'version', targetEntity: RecipeIngredientRecord::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $ingredients;

    /** @var Collection<int, RecipeStepRecord> */
    #[ORM\OneToMany(mappedBy: 'version', targetEntity: RecipeStepRecord::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $steps;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid', length: 36)]
        private string $id,
        #[ORM\Column(name: 'version_number', type: 'integer')]
        private int $versionNumber,
        #[ORM\Column(type: 'string', length: 24)]
        private string $status,
        #[ORM\Column(type: 'string', length: 180)]
        private string $title,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $description,
        #[ORM\Column(name: 'prep_minutes', type: 'integer', nullable: true)]
        private ?int $prepMinutes,
        #[ORM\Column(name: 'cook_minutes', type: 'integer', nullable: true)]
        private ?int $cookMinutes,
        #[ORM\Column(type: 'integer', nullable: true)]
        private ?int $servings,
        #[ORM\Column(type: 'string', length: 32, nullable: true)]
        private ?string $difficulty,
    ) {
        $this->ingredients = new ArrayCollection();
        $this->steps = new ArrayCollection();
    }

    public function attachToRecipe(RecipeRecord $recipe): void
    {
        $this->recipe = $recipe;
    }

    public function update(
        string $status,
        string $title,
        ?string $description,
        ?int $prepMinutes,
        ?int $cookMinutes,
        ?int $servings,
        ?string $difficulty,
    ): void {
        $this->status = $status;
        $this->title = $title;
        $this->description = $description;
        $this->prepMinutes = $prepMinutes;
        $this->cookMinutes = $cookMinutes;
        $this->servings = $servings;
        $this->difficulty = $difficulty;
    }

    public function id(): string { return $this->id; }
    public function versionNumber(): int { return $this->versionNumber; }
    public function status(): string { return $this->status; }
    public function title(): string { return $this->title; }
    public function description(): ?string { return $this->description; }
    public function prepMinutes(): ?int { return $this->prepMinutes; }
    public function cookMinutes(): ?int { return $this->cookMinutes; }
    public function servings(): ?int { return $this->servings; }
    public function difficulty(): ?string { return $this->difficulty; }

    public function addIngredient(RecipeIngredientRecord $ingredient): void
    {
        if (!$this->ingredients->contains($ingredient)) {
            $this->ingredients->add($ingredient);
            $ingredient->attachToVersion($this);
        }
    }

    public function removeIngredient(RecipeIngredientRecord $ingredient): void
    {
        $this->ingredients->removeElement($ingredient);
    }

    public function addStep(RecipeStepRecord $step): void
    {
        if (!$this->steps->contains($step)) {
            $this->steps->add($step);
            $step->attachToVersion($this);
        }
    }

    public function removeStep(RecipeStepRecord $step): void
    {
        $this->steps->removeElement($step);
    }

    public function findIngredient(int $position): ?RecipeIngredientRecord
    {
        foreach ($this->ingredients as $ingredient) {
            if ($ingredient->position() === $position) {
                return $ingredient;
            }
        }

        return null;
    }

    public function findStep(int $position): ?RecipeStepRecord
    {
        foreach ($this->steps as $step) {
            if ($step->position() === $position) {
                return $step;
            }
        }

        return null;
    }

    /** @return list<RecipeIngredientRecord> */
    public function ingredients(): array { return $this->ingredients->toArray(); }

    /** @return list<RecipeStepRecord> */
    public function steps(): array { return $this->steps->toArray(); }

    /** @param list<RecipeIngredientRecord> $ingredients */
    public function syncIngredients(array $ingredients): void
    {
        $desired = [];
        foreach ($ingredients as $ingredient) {
            $desired[$ingredient->position()] = $ingredient;
        }

        foreach ($this->ingredients->toArray() as $existing) {
            if (!isset($desired[$existing->position()])) {
                $this->removeIngredient($existing);
            }
        }

        foreach ($ingredients as $ingredient) {
            $this->addIngredient($ingredient);
        }
    }

    /** @param list<RecipeStepRecord> $steps */
    public function syncSteps(array $steps): void
    {
        $desired = [];
        foreach ($steps as $step) {
            $desired[$step->position()] = $step;
        }

        foreach ($this->steps->toArray() as $existing) {
            if (!isset($desired[$existing->position()])) {
                $this->removeStep($existing);
            }
        }

        foreach ($steps as $step) {
            $this->addStep($step);
        }
    }
}
