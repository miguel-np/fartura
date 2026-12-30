<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\RecipeCoverSelection;
use App\Recipe\Application\RecipeCoverSelectionRepository;
use App\Recipe\Domain\Model\RecipeId;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Closure;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineRecipeCoverSelectionRepository implements RecipeCoverSelectionRepository
{
    public function __construct(private Connection $connection) {}

    public function read(RecipeId $recipeId, string $authorId): ?RecipeCoverSelection
    {
        return $this->readSelection($recipeId, $authorId, false);
    }

    public function title(RecipeId $recipeId, string $authorId): ?string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT v.title FROM recipe r JOIN recipe_version v ON v.recipe_id = r.id WHERE r.id = :id AND r.author_id = :author AND r.deleted_at IS NULL ORDER BY v.version_number DESC LIMIT 1',
            ['id' => $recipeId->value(), 'author' => $authorId],
        );

        return false === $row ? null : ReadRow::string($row, 'title');
    }

    public function stage(RecipeId $recipeId, string $authorId, string $assetId, RecipeCoverSelection $expected): bool
    {
        if (!Uuid::isValid($assetId)) {
            return false;
        }

        return $this->mutate($recipeId, $authorId, $expected, function () use ($recipeId, $authorId, $assetId): bool {
            if (!$this->assetExists($assetId, $authorId, false)) {
                return false;
            }
            $this->connection->update('recipe', ['pending_cover_media_id' => $assetId], ['id' => $recipeId->value()]);

            return true;
        });
    }

    public function apply(RecipeId $recipeId, string $authorId, string $assetId, RecipeCoverSelection $expected): bool
    {
        if (!Uuid::isValid($assetId) || $expected->pendingId !== $assetId) {
            return false;
        }

        return $this->mutate($recipeId, $authorId, $expected, function () use ($recipeId, $authorId, $assetId): bool {
            if (!$this->assetExists($assetId, $authorId, true)) {
                return false;
            }
            $this->connection->update('recipe', [
                'cover_media_id' => $assetId,
                'pending_cover_media_id' => null,
            ], ['id' => $recipeId->value()]);

            return true;
        });
    }

    public function clearPending(RecipeId $recipeId, string $authorId, RecipeCoverSelection $expected): bool
    {
        return $this->mutate($recipeId, $authorId, $expected, function () use ($recipeId): bool {
            $this->connection->update('recipe', ['pending_cover_media_id' => null], ['id' => $recipeId->value()]);

            return true;
        });
    }

    public function removeCover(RecipeId $recipeId, string $authorId, RecipeCoverSelection $expected): bool
    {
        return $this->mutate($recipeId, $authorId, $expected, function () use ($recipeId): bool {
            $this->connection->update('recipe', ['cover_media_id' => null], ['id' => $recipeId->value()]);

            return true;
        });
    }

    private function readSelection(RecipeId $recipeId, string $authorId, bool $lock): ?RecipeCoverSelection
    {
        $row = $this->connection->fetchAssociative(
            'SELECT cover_media_id::text, pending_cover_media_id::text FROM recipe WHERE id = :id AND author_id = :author AND deleted_at IS NULL' . ($lock ? ' FOR UPDATE' : ''),
            ['id' => $recipeId->value(), 'author' => $authorId],
        );

        return false === $row ? null : new RecipeCoverSelection(
            ReadRow::nullableString($row, 'cover_media_id'),
            ReadRow::nullableString($row, 'pending_cover_media_id'),
        );
    }

    /** @param Closure():bool $change */
    private function mutate(RecipeId $recipeId, string $authorId, RecipeCoverSelection $expected, Closure $change): bool
    {
        return $this->connection->transactional(function () use ($recipeId, $authorId, $expected, $change): bool {
            $current = $this->readSelection($recipeId, $authorId, true);
            if (null === $current || $expected->currentId !== $current->currentId || $expected->pendingId !== $current->pendingId) {
                return false;
            }

            return $change();
        });
    }

    private function assetExists(string $assetId, string $authorId, bool $mustBeReady): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM media_asset WHERE id = :asset AND uploader_id = :author'
            . ($mustBeReady ? " AND status = 'ready'" : '') . ' FOR SHARE',
            ['asset' => $assetId, 'author' => $authorId],
        );
    }
}
