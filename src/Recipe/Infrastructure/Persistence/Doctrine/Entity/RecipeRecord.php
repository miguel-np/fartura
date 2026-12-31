<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recipe')]
#[ORM\UniqueConstraint(name: 'uniq_recipe_slug', columns: ['slug'])]
#[ORM\Index(name: 'idx_recipe_author', columns: ['author_id'])]
final class RecipeRecord
{
    /** @var Collection<int, RecipeVersionRecord> */
    #[ORM\OneToMany(mappedBy: 'recipe', targetEntity: RecipeVersionRecord::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['versionNumber' => 'ASC'])]
    private Collection $versions;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(name: 'comments_enabled', type: 'boolean', options: ['default' => true])]
    private bool $commentsEnabled = true;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid', length: 36)]
        private string $id,
        #[ORM\Column(type: 'string', length: 180)]
        private string $slug,
        #[ORM\Column(name: 'author_id', type: 'guid', length: 36)]
        private string $authorId,
        #[ORM\Column(name: 'cover_media_id', type: 'guid', length: 36, nullable: true)]
        private ?string $coverMediaId = null,
        #[ORM\Column(name: 'pending_cover_media_id', type: 'guid', length: 36, nullable: true)]
        private ?string $pendingCoverMediaId = null,
    ) {
        $this->versions = new ArrayCollection();
    }

    public function deletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function markDeleted(): void
    {
        $this->deletedAt ??= new \DateTimeImmutable();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function authorId(): string
    {
        return $this->authorId;
    }

    public function coverMediaId(): ?string
    {
        return $this->coverMediaId;
    }

    public function pendingCoverMediaId(): ?string
    {
        return $this->pendingCoverMediaId;
    }

    public function changeSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    public function changeCoverMedia(?string $coverMediaId): void
    {
        $this->coverMediaId = $coverMediaId;
    }

    public function addVersion(RecipeVersionRecord $version): void
    {
        if ($this->versions->contains($version)) {
            return;
        }

        $this->versions->add($version);
        $version->attachToRecipe($this);
    }

    public function removeVersion(RecipeVersionRecord $version): void
    {
        $this->versions->removeElement($version);
    }

    public function findVersion(int $versionNumber): ?RecipeVersionRecord
    {
        foreach ($this->versions as $version) {
            if ($version->versionNumber() === $versionNumber) {
                return $version;
            }
        }

        return null;
    }

    /** @return list<RecipeVersionRecord> */
    public function versions(): array
    {
        return array_values($this->versions->toArray());
    }
}
