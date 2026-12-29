<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Media\Application\Port\MediaAssetRepository;
use App\Recipe\Domain\Exception\RecipeVersionConflict;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\UI\Http\ApiErrorLocalizer;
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
        private ApiErrorLocalizer $apiErrorLocalizer,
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
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_NOT_FOUND, 'not_found', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_not_found')), $request);
        }

        if ('DELETE' === $request->getMethod()) {
            $recipe->detachCoverMedia();
            try {
                $this->recipes->save($recipe);
            } catch (RecipeVersionConflict) {
                return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.conflict')), $request);
            }

            return new JsonResponse(['coverMediaId' => null]);
        }

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(400, 'invalid_json', $this->apiErrorLocalizer->translate($request, 'api_error.invalid_json')), $request);
        }

        $mediaAssetId = is_array($payload) ? ($payload['mediaAssetId'] ?? null) : null;
        if (!is_string($mediaAssetId) || '' === trim($mediaAssetId)) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.media_id_required')), $request);
        }

        $asset = $this->assets->get($mediaAssetId);
        if (null === $asset || $asset->uploaderId() !== $user->getUserId()) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_NOT_FOUND, 'not_found', $this->apiErrorLocalizer->translate($request, 'api_error.media_not_found')), $request);
        }
        if ('ready' !== $asset->status()->value) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_CONFLICT, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.media_not_ready')), $request);
        }

        try {
            $recipe->attachCoverMedia($mediaAssetId);
        } catch (InvalidArgumentException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.cover_media_invalid')), $request);
        }

        try {
            $this->recipes->save($recipe);
        } catch (RecipeVersionConflict) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.conflict')), $request);
        }

        return new JsonResponse(['coverMediaId' => $mediaAssetId]);
    }
}
