<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeSlugGenerator;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\UI\Http\Request\RecipeCreateRequest;
use App\Shared\Security\PublicProfileUserInterface;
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
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_EDITOR')]
final class RecipeEditorialController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeLocalizationRepository $localizations,
        private readonly RecipeVersionFactory $versionFactory,
        private readonly RecipeLocalizationFactory $localizationFactory,
        private readonly RecipeSlugGenerator $slugGenerator,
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

        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = Recipe::create(
            $recipeId,
            $this->slugGenerator->generate($payload->title, 'es', $recipeId),
            $user->getUserId(),
            $this->versionFactory->draftVersion([
                'title' => $payload->title,
                'description' => $payload->description,
                'prepMinutes' => $payload->prepMinutes,
                'cookMinutes' => $payload->cookMinutes,
                'servings' => $payload->servings,
                'difficulty' => $payload->difficulty,
                'ingredients' => $payload->ingredients,
                'steps' => $payload->steps,
            ]),
        );

        try {
            $this->recipes->save($recipe);
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException('Recipe slug or published version already exists.');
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

        $recipe = $this->ownedRecipe($id, $user);

        $versions = $recipe->versions();
        if ([] === $versions) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        }

        $latest = $versions[count($versions) - 1];
        try {
            $translation = $this->localizationFactory->create($recipe, $latest, $locale, $request->toArray());
            $this->localizations->save($translation);
        } catch (RecipeSlugConflict) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_slug_conflict')), $request);
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(422, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.translation_invalid')), $request);
        } catch (UniqueConstraintViolationException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_slug_conflict')), $request);
        }

        return new JsonResponse(['id' => $id, 'locale' => $locale, 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/archive', name: 'editor_recipe_archive_api', methods: ['POST'], format: 'json')]
    public function archive(string $id, Request $request, #[CurrentUser] PublicProfileUserInterface $user): JsonResponse
    {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_archive')) {
            return $this->apiErrorLocalizer->localize(
                ApiErrorResponse::create(403, 'forbidden', $this->apiErrorLocalizer->translate($request, 'api_error.forbidden')),
                $request,
            );
        }

        $recipe = $this->ownedRecipe($id, $user);
        if ([] === $recipe->versions()) {
            return $this->apiErrorLocalizer->localize(
                ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')),
                $request,
            );
        }

        $recipe->archive();
        $this->recipes->save($recipe);

        return new JsonResponse(['id' => $id, 'status' => 'archived']);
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

        $recipe = $this->ownedRecipe($id, $user);

        $versions = $recipe->versions();
        if ([] === $versions) {
            throw new ConflictHttpException('Recipe has no versions.');
        }

        $latest = $versions[count($versions) - 1];

        try {
            $recipe->publishVersion($latest->versionNumber());
            $this->recipes->publish($recipe, $latest->versionNumber(), 'es');
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        } catch (UniqueConstraintViolationException) {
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

        $recipe = $this->ownedRecipe($id, $user);

        $versions = $recipe->versions();
        if ([] === $versions) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        }

        $latest = $versions[count($versions) - 1];
        try {
            if (RecipeStatus::Draft === $latest->status()) {
                $recipe->publishVersion($latest->versionNumber());
            } elseif (RecipeStatus::Published !== $latest->status()) {
                return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.current_version_only')), $request);
            }

            $this->recipes->publish($recipe, $latest->versionNumber(), $locale);
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.recipe_unpublishable')), $request);
        } catch (UniqueConstraintViolationException) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(409, 'conflict', $this->apiErrorLocalizer->translate($request, 'api_error.publication_conflict')), $request);
        }

        return new JsonResponse(['id' => $id, 'status' => 'published', 'locale' => $locale]);
    }

    private function ownedRecipe(string $id, PublicProfileUserInterface $user): Recipe
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw new UnprocessableEntityHttpException('Recipe id is invalid.');
        }

        if (null === $recipe) {
            throw new NotFoundHttpException('Recipe not found.');
        }

        if ($recipe->authorId() !== $user->getUserId()) {
            throw new AccessDeniedHttpException('You cannot publish another author’s recipe.');
        }

        return $recipe;
    }

    private function isValidCsrfToken(Request $request, string $tokenId): bool
    {
        $token = trim((string) $request->headers->get('X-CSRF-TOKEN', ''));

        return '' !== $token && $this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token));
    }
}
