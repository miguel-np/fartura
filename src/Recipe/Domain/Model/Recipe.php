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
        private ?string $coverMediaId = null,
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
        ?string $coverMediaId = null,
    ): self {
        $recipe = new self($id, $slug, $authorId, $coverMediaId);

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

        if (RecipeStatus::Published === $version->status() && null !== $this->publishedVersion()) {
            throw new InvalidArgumentException('A recipe can only have one published version.');
        }

        $this->versions[] = $version;
        usort($this->versions, static fn(RecipeVersion $a, RecipeVersion $b): int => $a->versionNumber() <=> $b->versionNumber());
    }

    public function publishVersion(int $versionNumber): void
    {
        $target = null;

        foreach ($this->versions as $version) {
            if ($version->versionNumber() === $versionNumber) {
                $target = $version;
                break;
            }
        }

        if (null === $target) {
            throw new InvalidArgumentException('Recipe version does not exist.');
        }

        foreach ($this->versions as $version) {
            if ($version !== $target && RecipeStatus::Published === $version->status()) {
                $version->archive();
            }
        }

        $target->publish();
    }

    /**
     * Withdraw the entire recipe from public publication while retaining its history
     * and associated community records. Republishing an archived version restores
     * public visibility through the normal publication flow.
     */
    public function archive(): void
    {
        if ([] === $this->versions) {
            throw new InvalidArgumentException('A recipe without versions cannot be archived.');
        }

        foreach ($this->versions as $version) {
            if (RecipeStatus::Archived !== $version->status()) {
                $version->archive();
            }
        }
    }

    public function changeSlug(Slug $slug): void
    {
        $this->slug = $slug;
    }

    public function attachCoverMedia(string $mediaAssetId): void
    {
        $mediaAssetId = trim($mediaAssetId);
        if ('' === $mediaAssetId) {
            throw new InvalidArgumentException('Cover media id cannot be empty.');
        }

        $this->coverMediaId = $mediaAssetId;
    }

    public function detachCoverMedia(): void
    {
        $this->coverMediaId = null;
    }


    public function id(): RecipeId
    {
        return $this->id;
    }
    public function slug(): Slug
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

    /** @return list<RecipeVersion> */
    public function versions(): array
    {
        return $this->versions;
    }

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
