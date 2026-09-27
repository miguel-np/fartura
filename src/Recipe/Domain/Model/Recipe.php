<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

use InvalidArgumentException;

final class Recipe
{
    /** @var list<RecipeVersion> */
    private array $versions = [];

    private function __construct(
        private readonly RecipeId $id,
        private Slug $slug,
        private readonly string $authorId,
    ) {
        if ('' === trim($authorId)) {
            throw new InvalidArgumentException('Author id cannot be empty.');
        }
    }

    public static function create(RecipeId $id, Slug $slug, string $authorId, RecipeVersion $initialVersion): self
    {
        $recipe = new self($id, $slug, $authorId);
        $recipe->addVersion($initialVersion);

        return $recipe;
    }

    /**
     * @param list<RecipeVersion> $versions
     */
    public static function reconstitute(
        RecipeId $id,
        Slug $slug,
        string $authorId,
        array $versions,
    ): self {
        $recipe = new self($id, $slug, $authorId);
        foreach ($versions as $version) {
            $recipe->addVersion($version);
        }

        return $recipe;
    }

    public function addVersion(RecipeVersion $version): void
    {
        foreach ($this->versions as $existing) {
            if ($existing->versionNumber() === $version->versionNumber()) {
                throw new InvalidArgumentException('Recipe version number already exists.');
            }
        }

        $this->versions[] = $version;
        usort($this->versions, static fn (RecipeVersion $a, RecipeVersion $b): int => $a->versionNumber() <=> $b->versionNumber());
    }

    public function changeSlug(Slug $slug): void
    {
        $this->slug = $slug;
    }

    public function id(): RecipeId { return $this->id; }
    public function slug(): Slug { return $this->slug; }
    public function authorId(): string { return $this->authorId; }

    /** @return list<RecipeVersion> */
    public function versions(): array { return $this->versions; }

    public function publishedVersion(): ?RecipeVersion
    {
        foreach (array_reverse($this->versions) as $version) {
            if (RecipeStatus::Published === $version->status()) {
                return $version;
            }
        }

        return null;
    }
}
