<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_EDITOR')]
final class RecipeEditorialController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
    ) {}

    #[Route('/api/editor/recipes', name: 'editor_recipe_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        $payload = $request->toArray();
        $title = trim((string) ($payload['title'] ?? ''));
        $slug = trim((string) ($payload['slug'] ?? ''));

        if ('' === $title || '' === $slug) {
            return new JsonResponse(['error' => 'title and slug are required'], 422);
        }

        $version = RecipeVersion::draft(
            1,
            $title,
            isset($payload['description']) ? (string) $payload['description'] : null,
            isset($payload['prepMinutes']) ? (int) $payload['prepMinutes'] : null,
            isset($payload['cookMinutes']) ? (int) $payload['cookMinutes'] : null,
            isset($payload['servings']) ? (int) $payload['servings'] : null,
            isset($payload['difficulty']) ? (string) $payload['difficulty'] : null,
        );

        foreach (($payload['ingredients'] ?? []) as $position => $ingredient) {
            $version->addIngredient(new RecipeIngredient(
                (string) ($ingredient['reference'] ?? ''),
                isset($ingredient['quantity']) ? (string) $ingredient['quantity'] : null,
                (string) ($ingredient['unit'] ?? 'unidad'),
                isset($ingredient['preparation']) ? (string) $ingredient['preparation'] : null,
                $position + 1,
                (bool) ($ingredient['optional'] ?? false),
            ));
        }

        foreach (($payload['steps'] ?? []) as $position => $step) {
            $version->addStep(new RecipeStep(
                $position + 1,
                (string) ($step['instruction'] ?? ''),
                isset($step['durationSeconds']) ? (int) $step['durationSeconds'] : null,
                isset($step['temperatureCelsius']) ? (int) $step['temperatureCelsius'] : null,
            ));
        }

        $recipe = Recipe::create(
            RecipeId::fromString(Uuid::v7()->toRfc4122()),
            Slug::fromString($slug),
            $user->getUserId(),
            $version,
        );

        try {
            $this->recipes->save($recipe);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'Recipe slug or published version already exists.'], 409);
        }

        return new JsonResponse(['id' => $recipe->id()->value(), 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/publish', name: 'editor_recipe_publish', methods: ['POST'])]
    public function publish(string $id): JsonResponse
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            return new JsonResponse(['error' => 'Recipe id is invalid.'], 422);
        }

        if (null === $recipe) {
            return new JsonResponse(['error' => 'Recipe not found'], 404);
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
}
