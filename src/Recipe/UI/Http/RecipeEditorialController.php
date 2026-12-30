<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeDraftInput;
use App\Recipe\Application\RecipeEditorialActor;
use App\Recipe\Application\RecipeEditorialService;
use App\Recipe\Application\RecipeEditorialVersionNotCurrent;
use App\Recipe\Application\RecipeTranslationInput;
use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Exception\RecipeVersionConflict;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\UI\Http\Request\RecipeCreateRequest;
use App\Shared\Security\PublicProfileUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use App\Shared\UI\Http\ApiErrorLocalizer;
use App\Shared\UI\Http\ApiErrorResponse;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(RecipePublisherPolicy::ATTRIBUTE)]
final class RecipeEditorialController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeEditorialService $editorial,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly ApiErrorLocalizer $apiErrorLocalizer,
    ) {}

    #[Route('/api/editor/recipes', name: 'editor_recipe_create', methods: ['POST'], format: 'json')]
    public function create(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        RecipeCreateRequest $payload,
        #[CurrentUser]
        PublicProfileUserInterface $user,
    ): JsonResponse {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_create')) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        try {
            $input = RecipeDraftInput::fromArray([
                'title' => $payload->title,
                'description' => $payload->description,
                'prepMinutes' => $payload->prepMinutes,
                'cookMinutes' => $payload->cookMinutes,
                'servings' => $payload->servings,
                'difficulty' => $payload->difficulty,
                'ingredients' => $payload->ingredients,
                'steps' => $payload->steps,
            ]);
            $recipe = $this->editorial->create($this->editorialActor($user), $input);
        } catch (RecipeSlugConflict|UniqueConstraintViolationException) {
            throw new ConflictHttpException('A unique recipe slug could not be reserved. Retry the request.');
        } catch (InvalidArgumentException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(422, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.validation_failed')), $request);
        }

        return new JsonResponse(['id' => $recipe->id()->value(), 'slug' => $recipe->slug()->value(), 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/translations/{locale}', name: 'editor_recipe_translation_save', methods: ['PUT'])]
    public function saveTranslation(
        string $id,
        string $locale,
        Request $request,
        #[CurrentUser]
        PublicProfileUserInterface $user,
    ): JsonResponse {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_translation_save')) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(403, 'forbidden', $this->apiErrorLocalizer->translate($request, 'api_error.forbidden')), $request);
        }

        $recipe = $this->accessibleRecipe($id, $user);

        $versions = $recipe->versions();
        if ([] === $versions) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        }

        $latest = $versions[count($versions) - 1];
        try {
            $this->editorial->saveTranslation($this->editorialActor($user), $recipe, $latest->versionNumber(), $locale, RecipeTranslationInput::fromArray($request->toArray()));
        } catch (RecipeVersionConflict) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.current_version_only')), $request);
        } catch (RecipeSlugConflict) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_slug_conflict')), $request);
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(422, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.translation_invalid')), $request);
        } catch (UniqueConstraintViolationException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_slug_conflict')), $request);
        }

        return new JsonResponse(['id' => $id, 'locale' => $locale, 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/publish', name: 'editor_recipe_publish', methods: ['POST'], format: 'json')]
    public function publish(string $id, Request $request, #[CurrentUser] PublicProfileUserInterface $user): JsonResponse
    {
        if (null === $user->publicDisplayName()) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.public_name_required')), $request);
        }

        if (!$this->isValidCsrfToken($request, 'editorial_recipe_publish')) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(403, 'forbidden', $this->apiErrorLocalizer->translate($request, 'api_error.forbidden')), $request);
        }

        $recipe = $this->accessibleRecipe($id, $user);

        $versions = $recipe->versions();
        if ([] === $versions) {
            throw new ConflictHttpException('Recipe has no versions.');
        }

        $latest = $versions[count($versions) - 1];

        try {
            $this->editorial->publishPrimary($this->editorialActor($user), $recipe, $latest->versionNumber());
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        } catch (RecipeVersionConflict|UniqueConstraintViolationException) {
            throw new ConflictHttpException('Recipe publication conflicted with another concurrent publication. Retry.');
        }

        return new JsonResponse(['id' => $id, 'status' => 'published', 'locale' => 'es']);
    }

    #[Route('/api/editor/recipes/{id}/translations/{locale}/publish', name: 'editor_recipe_translation_publish', methods: ['POST'])]
    public function publishTranslation(
        string $id,
        string $locale,
        Request $request,
        #[CurrentUser]
        PublicProfileUserInterface $user,
    ): JsonResponse {
        if (null === $user->publicDisplayName()) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.public_name_required')), $request);
        }

        if (!$this->isValidCsrfToken($request, 'editor_recipe_translation_publish')) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(403, 'forbidden', $this->apiErrorLocalizer->translate($request, 'api_error.forbidden')), $request);
        }

        $recipe = $this->accessibleRecipe($id, $user);

        $versions = $recipe->versions();
        if ([] === $versions) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        }

        $latest = $versions[count($versions) - 1];
        try {
            $this->editorial->publishTranslation($this->editorialActor($user), $recipe, $latest->versionNumber(), $locale);
        } catch (RecipeEditorialVersionNotCurrent) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.current_version_only')), $request);
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        } catch (RecipeVersionConflict|UniqueConstraintViolationException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.publication_conflict')), $request);
        }

        return new JsonResponse(['id' => $id, 'status' => 'published', 'locale' => $locale]);
    }

    private function editorialActor(PublicProfileUserInterface $user): RecipeEditorialActor
    {
        // The dedicated publisher may manage only their own recipes.
        return new RecipeEditorialActor($user->getUserId(), false);
    }

    private function accessibleRecipe(string $id, PublicProfileUserInterface $user): Recipe
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw new UnprocessableEntityHttpException('Recipe id is invalid.');
        }

        if (null === $recipe || $recipe->authorId() !== $user->getUserId()) {
            throw new NotFoundHttpException('Recipe not found.');
        }

        return $recipe;
    }

    private function isValidCsrfToken(Request $request, string $tokenId): bool
    {
        $token = trim((string) $request->headers->get('X-CSRF-TOKEN', ''));

        return '' !== $token && $this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token));
    }
}
