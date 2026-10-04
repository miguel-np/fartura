<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {}

    #[Route('/api/editor/recipes', name: 'editor_recipe_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] UserRecord $user): JsonResponse
    {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_create')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

        $payload = $request->toArray();
        $translations = is_array($payload['translations'] ?? null) ? $payload['translations'] : [];
        $spanish = is_array($translations['es'] ?? null) ? array_replace($payload, $translations['es']) : $payload;
        $title = trim((string) ($spanish['title'] ?? ''));
        $slug = trim((string) ($spanish['slug'] ?? ''));

        if ('' === $title || '' === $slug) {
            return new JsonResponse(['error' => 'title and slug are required'], 422);
        }

        try {
            $recipe = Recipe::create(
                RecipeId::fromString(Uuid::v7()->toRfc4122()),
                Slug::fromString($slug),
                $user->getUserId(),
                $this->versionFactory->draftVersion($spanish),
            );
            $latest = $recipe->versions()[0];
            $localizations = [];
            foreach ($translations as $locale => $translation) {
                if (!is_array($translation)) {
                    throw new InvalidArgumentException('Recipe translation is invalid.');
                }
                $localizations[] = $this->localizationFactory->create($recipe, $latest, (string) $locale, $translation);
            }

            $this->recipes->save($recipe);
            foreach ($localizations as $localization) {
                $this->localizations->save($localization);
            }
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe slug or published version already exists.'], 409);
        }

        return new JsonResponse(['id' => $recipe->id()->value(), 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/translations/{locale}', name: 'editor_recipe_translation_save', methods: ['PUT'])]
    public function saveTranslation(
        string $id,
        string $locale,
        Request $request,
        #[CurrentUser] UserRecord $user,
    ): JsonResponse {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_translation_save')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

        $recipe = $this->ownedRecipe($id, $user);
        if ($recipe instanceof JsonResponse) {
            return $recipe;
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            return new JsonResponse(['error' => 'Recipe has no versions.'], 409);
        }

        $latest = $versions[count($versions) - 1];
        try {
            $translation = $this->localizationFactory->create($recipe, $latest, $locale, $request->toArray());
            $this->localizations->save($translation);
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe slug is already in use for this locale.'], 409);
        }

        return new JsonResponse(['id' => $id, 'locale' => $locale, 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/publish', name: 'editor_recipe_publish', methods: ['POST'])]
    public function publish(string $id, Request $request, #[CurrentUser] UserRecord $user): JsonResponse
    {
        if (null === $user->publicDisplayName()) {
            return new JsonResponse(['error' => 'A public display name is required before publishing recipes.'], 409);
        }

        if (!$this->isValidCsrfToken($request, 'editorial_recipe_publish')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

        $recipe = $this->ownedRecipe($id, $user);
        if ($recipe instanceof JsonResponse) {
            return $recipe;
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            return new JsonResponse(['error' => 'Recipe has no versions.'], 409);
        }

        $latest = $versions[count($versions) - 1];

        try {
            $recipe->publishVersion($latest->versionNumber());
            $this->recipes->publish($recipe, $latest->versionNumber(), 'es');
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe publication conflicted with another concurrent publication. Retry.'], 409);
        }

        return new JsonResponse(['id' => $id, 'status' => 'published', 'locale' => 'es']);
    }

    #[Route('/api/editor/recipes/{id}/translations/{locale}/publish', name: 'editor_recipe_translation_publish', methods: ['POST'])]
    public function publishTranslation(
        string $id,
        string $locale,
        Request $request,
        #[CurrentUser] UserRecord $user,
    ): JsonResponse {
        if (null === $user->publicDisplayName()) {
            return new JsonResponse(['error' => 'A public display name is required before publishing recipes.'], 409);
        }

        if (!$this->isValidCsrfToken($request, 'editor_recipe_translation_publish')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

        $recipe = $this->ownedRecipe($id, $user);
        if ($recipe instanceof JsonResponse) {
            return $recipe;
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            return new JsonResponse(['error' => 'Recipe has no versions.'], 409);
        }

        $latest = $versions[count($versions) - 1];
        try {
            if (RecipeStatus::Draft === $latest->status()) {
                $recipe->publishVersion($latest->versionNumber());
            } elseif (RecipeStatus::Published !== $latest->status()) {
                return new JsonResponse(['error' => 'Only the current recipe version can be published.'], 409);
            }

            $this->recipes->publish($recipe, $latest->versionNumber(), $locale);
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe publication conflicted with another concurrent publication. Retry.'], 409);
        }

        return new JsonResponse(['id' => $id, 'status' => 'published', 'locale' => $locale]);
    }

    private function ownedRecipe(string $id, IdentifiableUserInterface $user): Recipe|JsonResponse
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            return new JsonResponse(['error' => 'Recipe id is invalid.'], 422);
        }

        if (null === $recipe) {
            return new JsonResponse(['error' => 'Recipe not found'], 404);
        }

        if ($recipe->authorId() !== $user->getUserId()) {
            return new JsonResponse(['error' => 'You cannot publish another author’s recipe.'], 403);
        }

        return $recipe;
    }

    private function isValidCsrfToken(Request $request, string $tokenId): bool
    {
        $token = trim((string) $request->headers->get('X-CSRF-TOKEN', ''));

        return '' !== $token && $this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token));
    }
}
