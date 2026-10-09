<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Media\Application\Port\MediaAssetRepository;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\UI\Http\ApiErrorResponse;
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
            return ApiErrorResponse::create(Response::HTTP_NOT_FOUND, 'not_found', 'Recipe not found.');
        }

        if ('DELETE' === $request->getMethod()) {
            $recipe->detachCoverMedia();
            $this->recipes->save($recipe);

            return new JsonResponse(['coverMediaId' => null]);
        }

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\\JsonException) {
            return ApiErrorResponse::create(400, 'invalid_json', 'Request body contains invalid JSON.');
        }

        $mediaAssetId = is_array($payload) ? ($payload['mediaAssetId'] ?? null) : null;
        if (!is_string($mediaAssetId) || '' === trim($mediaAssetId)) {
            return ApiErrorResponse::create(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation_failed', 'mediaAssetId is required.');
        }

        $asset = $this->assets->get($mediaAssetId);
        if (null === $asset || $asset->uploaderId() !== $user->getUserId()) {
            return ApiErrorResponse::create(Response::HTTP_NOT_FOUND, 'not_found', 'Media asset not found.');
        }
        if ('ready' !== $asset->status()->value) {
            return ApiErrorResponse::create(Response::HTTP_CONFLICT, 'conflict', 'Media asset is not ready.');
        }

        try {
            $recipe->attachCoverMedia($mediaAssetId);
        } catch (InvalidArgumentException) {
            return ApiErrorResponse::create(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation_failed', 'The selected media asset cannot be used as a recipe cover.');
        }

        $this->recipes->save($recipe);

        return new JsonResponse(['coverMediaId' => $mediaAssetId]);
    }
}
