<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_EDITOR')]
final class RecipeEditorialController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeVersionFactory $versionFactory,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {}

    #[Route('/api/editor/recipes', name: 'editor_recipe_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_create')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

        $payload = $request->toArray();
        $title = trim((string) ($payload['title'] ?? ''));
        $slug = trim((string) ($payload['slug'] ?? ''));

        if ('' === $title || '' === $slug) {
            return new JsonResponse(['error' => 'title and slug are required'], 422);
        }

        $recipe = Recipe::create(
            RecipeId::fromString(Uuid::v7()->toRfc4122()),
            Slug::fromString($slug),
            $user->getUserId(),
            $this->versionFactory->draftVersion($payload),
        );

        try {
            $this->recipes->save($recipe);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe slug or published version already exists.'], 409);
        }

        return new JsonResponse(['id' => $recipe->id()->value(), 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/publish', name: 'editor_recipe_publish', methods: ['POST'])]
    public function publish(string $id, Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        if (!$this->isValidCsrfToken($request, 'editorial_recipe_publish')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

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

        $versions = $recipe->versions();
        if ([] === $versions) {
            return new JsonResponse(['error' => 'Recipe has no versions.'], 409);
        }

        $latest = $versions[count($versions) - 1];

        try {
            $recipe->publishVersion($latest->versionNumber());
            $this->recipes->save($recipe);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe publication conflicted with another concurrent publication. Retry.'], 409);
        }

        return new JsonResponse(['id' => $id, 'status' => 'published']);
    }

    private function isValidCsrfToken(Request $request, string $tokenId): bool
    {
        $token = trim((string) $request->headers->get('X-CSRF-TOKEN', ''));

        return '' !== $token && $this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token));
    }
}
