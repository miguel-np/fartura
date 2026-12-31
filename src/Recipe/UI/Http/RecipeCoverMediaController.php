<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Media\Application\Port\MediaAssetRepository;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use App\Shared\UI\Http\ApiErrorLocalizer;
use App\Shared\UI\Http\ApiErrorResponse;
use App\Shared\UI\Http\EditorialMediaCsrf;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted(RecipePublisherPolicy::ATTRIBUTE)]
final readonly class RecipeCoverMediaController
{
    public function __construct(
        private RecipeRepository $recipes,
        private MediaAssetRepository $assets,
        private ApiErrorLocalizer $apiErrorLocalizer,
        private EditorialMediaCsrf $csrf,
    ) {}

    #[Route('/api/editor/recipes/{recipeId}/cover', name: 'editor_recipe_cover_media', methods: ['PUT', 'DELETE'])]
    public function __invoke(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        $this->csrf->requireValid($request, EditorialMediaCsrf::COVER);

        try {
            $recipe = $this->recipes->get(RecipeId::fromString($recipeId));
        } catch (\Throwable) {
            $recipe = null;
        }

        if (null === $recipe || $recipe->authorId() !== $user->getUserId()) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_NOT_FOUND, 'not_found', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_not_found')), $request);
        }

        if ('DELETE' === $request->getMethod()) {
            if (!$this->recipes->updateCoverMedia($recipe->id(), $user->getUserId(), null)) {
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

        if (!Uuid::isValid($mediaAssetId)) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.cover_media_invalid')), $request);
        }
        $mediaAssetId = Uuid::fromString($mediaAssetId)->toRfc4122();
        $asset = $this->assets->get($mediaAssetId);
        if (null === $asset || $asset->uploaderId() !== $user->getUserId()) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_NOT_FOUND, 'not_found', $this->apiErrorLocalizer->translate($request, 'api_error.media_not_found')), $request);
        }
        if ('ready' !== $asset->status()->value) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(Response::HTTP_CONFLICT, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.media_not_ready')), $request);
        }

        if (!$this->recipes->updateCoverMedia($recipe->id(), $user->getUserId(), $mediaAssetId)) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.conflict')), $request);
        }

        return new JsonResponse(['coverMediaId' => $mediaAssetId]);
    }
}
