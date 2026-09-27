<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recipe')]
#[ORM\UniqueConstraint(name: 'uniq_recipe_slug', columns: ['slug'])]
final class RecipeRecord
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid', length: 36)]
    private string $id;

    #[ORM\Column(type: 'string', length: 180)]
    private string $slug;

    #[ORM\Column(name: 'author_id', type: 'string', length: 180)]
    private string $authorId;

    /** @var list<RecipeVersionRecord> */
    #[ORM\OneToMany(mappedBy: 'recipe', targetEntity: RecipeVersionRecord::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['versionNumber' => 'ASC'])]
    private array $versions = [];

    public function __construct(string $id, string $slug, string $authorId)
    {
        $this->id = $id;
        $this->slug = $slug;
        $this->authorId = $authorId;
    }

    public function id(): string { return $this->id; }
    public function slug(): string { return $this->slug; }
    public function authorId(): string { return $this->authorId; }

    public function changeSlug(string $slug): void { $this->slug = $slug; }

    /** @param list<RecipeVersionRecord> $versions */
    public function replaceVersions(array $versions): void
    {
        foreach ($this->versions as $version) {
            $version->detach();
        }

        $this->versions = [];
        foreach ($versions as $version) {
            $this->versions[] = $version;
            $version->attachToRecipe($this);
        }
    }

    /** @return list<RecipeVersionRecord> */
    public function versions(): array { return $this->versions; }
}
