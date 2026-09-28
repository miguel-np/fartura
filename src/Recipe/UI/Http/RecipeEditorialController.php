<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\UI\Http\Request\RecipeCreateRequest;
use App\Shared\Security\IdentifiableUserInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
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

    #[Route('/api/editor/recipes', name: 'editor_recipe_create', methods: ['POST'], format: 'json')]
    public function create(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        RecipeCreateRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        if (!$this->isValidCsrfToken($request, 'editor_recipe_create')) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $recipe = Recipe::create(
            RecipeId::fromString(Uuid::v7()->toRfc4122()),
            Slug::fromString($payload->slug),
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

        return new JsonResponse(['id' => $recipe->id()->value(), 'status' => 'draft'], 201);
    }

    #[Route('/api/editor/recipes/{id}/publish', name: 'editor_recipe_publish', methods: ['POST'], format: 'json')]
    public function publish(string $id, Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        if (!$this->isValidCsrfToken($request, 'editorial_recipe_publish')) {
            return new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
        }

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

        $versions = $recipe->versions();
        if ([] === $versions) {
            throw new ConflictHttpException('Recipe has no versions.');
        }

        $latest = $versions[count($versions) - 1];

        try {
            $recipe->publishVersion($latest->versionNumber());
            $this->recipes->save($recipe);
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException('Recipe publication conflicted with another concurrent publication. Retry.');
        }

        return new JsonResponse(['id' => $id, 'status' => 'published']);
    }

    private function isValidCsrfToken(Request $request, string $tokenId): bool
    {
        $token = trim((string) $request->headers->get('X-CSRF-TOKEN', ''));

        return '' !== $token && $this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token));
    }
}
