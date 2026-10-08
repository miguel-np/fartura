<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Media\Application\Port\MediaAssetRepository;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final readonly class RecipeCoverMediaController
{
    public function __construct(
        private RecipeRepository $recipes,
        private MediaAssetRepository $assets,
    ) {}

    #[Route('/api/editor/recipes/{recipeId}/cover', name: 'editor_recipe_cover_media', methods: ['PUT', 'DELETE'])]
    public function __invoke(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($recipeId));
        } catch (\Throwable) {
            $recipe = null;
        }

        if (null === $recipe || $recipe->authorId() !== $user->getUserId()) {
            return new JsonResponse(['error' => 'Recipe not found.'], Response::HTTP_NOT_FOUND);
        }

        if ('DELETE' === $request->getMethod()) {
            $recipe->detachCoverMedia();
            $this->recipes->save($recipe);

            return new JsonResponse(['coverMediaId' => null]);
        }

        $payload = json_decode($request->getContent(), true);
        $mediaAssetId = is_array($payload) ? ($payload['mediaAssetId'] ?? null) : null;
        if (!is_string($mediaAssetId) || '' === trim($mediaAssetId)) {
            return new JsonResponse(['error' => 'mediaAssetId is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $asset = $this->assets->get($mediaAssetId);
        if (null === $asset || $asset->uploaderId() !== $user->getUserId()) {
            return new JsonResponse(['error' => 'Media asset not found.'], Response::HTTP_NOT_FOUND);
        }
        if ('ready' !== $asset->status()->value) {
            return new JsonResponse(['error' => 'Media asset is not ready.'], Response::HTTP_CONFLICT);
        }

        try {
            $recipe->attachCoverMedia($mediaAssetId);
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->recipes->save($recipe);

        return new JsonResponse(['coverMediaId' => $mediaAssetId]);
    }
}
