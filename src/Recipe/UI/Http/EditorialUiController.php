<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\IdentifiableUserInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_EDITOR')]
final class EditorialUiController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeVersionFactory $versionFactory,
    ) {}

    #[Route('/editor/recetas', name: 'editorial_recipe_list', methods: ['GET'])]
    public function list(#[CurrentUser] IdentifiableUserInterface $user): Response
    {
        $recipes = array_map(
            static function (Recipe $recipe): array {
                $versions = $recipe->versions();
                $latest = [] === $versions ? null : $versions[count($versions) - 1];

                return [
                    'id' => $recipe->id()->value(),
                    'slug' => $recipe->slug()->value(),
                    'title' => $latest?->title() ?? '(sin título)',
                    'latest_status' => $latest?->status(),
                    'published' => null !== $recipe->publishedVersion(),
                    'publishable' => null !== $latest && RecipeStatus::Draft === $latest->status(),
                ];
            },
            $this->recipes->findByAuthor($user->getUserId()),
        );

        return $this->render('editorial/list.html.twig', [
            'recipes' => $recipes,
        ]);
    }

    #[Route('/editor/recetas/nueva', name: 'editorial_recipe_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->render('editorial/new.html.twig', ['errors' => [], 'old' => []]);
        }

        if (!$this->isCsrfTokenValid('editorial_recipe', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $payload = $this->normalizePayload($request->request->all());

        try {
            $recipe = Recipe::create(
                RecipeId::fromString(Uuid::v7()->toRfc4122()),
                $this->resolveSlug($payload),
                $user->getUserId(),
                $this->versionFactory->draftVersion($payload),
            );

            $this->recipes->save($recipe);
        } catch (InvalidArgumentException $exception) {
            return $this->render('editorial/new.html.twig', [
                'errors' => [$exception->getMessage()],
                'old' => $payload,
            ], new Response('', 422));
        } catch (UniqueConstraintViolationException) {
            return $this->render('editorial/new.html.twig', [
                'errors' => ['Ya existe una receta con ese slug. Elige otro.'],
                'old' => $payload,
            ], new Response('', 409));
        }

        $this->addFlash('success', 'Receta creada como borrador. Puedes publicarla cuando quieras.');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }


    #[Route('/editor/recetas/{id}/editar', name: 'editorial_recipe_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw $this->createNotFoundException('Recipe id is invalid.');
        }

        if (null === $recipe) {
            throw $this->createNotFoundException('Recipe not found.');
        }

        if ($recipe->authorId() !== $user->getUserId()) {
            throw $this->createAccessDeniedException('You cannot edit another author’s recipe.');
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            throw $this->createNotFoundException('Recipe has no editable version.');
        }

        $latest = $versions[count($versions) - 1];
        $old = $this->payloadFromVersion($latest, $recipe->slug()->value());

        if (!$request->isMethod('POST')) {
            return $this->render('editorial/new.html.twig', [
                'errors' => [],
                'old' => $old,
                'edit_mode' => true,
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
            ]);
        }

        if (!$this->isCsrfTokenValid('editorial_recipe_edit_' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $payload = $this->normalizePayload($request->request->all());
        $payload['slug'] = $recipe->slug()->value();

        try {
            $recipe->addVersion($this->versionFactory->draftVersion($payload, $latest->versionNumber() + 1));
            $this->recipes->save($recipe);
        } catch (InvalidArgumentException $exception) {
            return $this->render('editorial/new.html.twig', [
                'errors' => [$exception->getMessage()],
                'old' => $payload,
                'edit_mode' => true,
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
            ], new Response('', 422));
        } catch (UniqueConstraintViolationException) {
            return $this->render('editorial/new.html.twig', [
                'errors' => ['No se ha podido guardar la nueva versión por un conflicto concurrente. Inténtalo de nuevo.'],
                'old' => $payload,
                'edit_mode' => true,
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
            ], new Response('', 409));
        }

        $this->addFlash('success', 'Nueva versión guardada como borrador.');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }

    #[Route('/editor/recetas/{id}/publicar', name: 'editorial_recipe_publish', methods: ['POST'])]
    public function publish(string $id, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('editorial_recipe_publish', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw $this->createNotFoundException('Recipe id is invalid.');
        }

        if (null === $recipe) {
            throw $this->createNotFoundException('Recipe not found.');
        }

        if ($recipe->authorId() !== $user->getUserId()) {
            throw $this->createAccessDeniedException('You cannot publish another author’s recipe.');
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            $this->addFlash('error', 'La receta no tiene versiones que publicar.');

            return $this->redirectToRoute('editorial_recipe_list', [], 303);
        }

        $latest = $versions[count($versions) - 1];

        try {
            $recipe->publishVersion($latest->versionNumber());
            $this->recipes->save($recipe);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'La receta necesita al menos un ingrediente y un paso para publicarse.');

            return $this->redirectToRoute('editorial_recipe_list', [], 303);
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('error', 'La publicación ha entrado en conflicto con otra publicación concurrente. Inténtalo de nuevo.');

            return $this->redirectToRoute('editorial_recipe_list', [], 303);
        }

        $this->addFlash('success', 'Receta publicada correctamente.');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }


    /**
     * @return array<string, mixed>
     */
    private function payloadFromVersion(\App\Recipe\Domain\Model\RecipeVersion $version, string $slug): array
    {
        return [
            'title' => $version->title(),
            'slug' => $slug,
            'description' => $version->description() ?? '',
            'prepMinutes' => $version->prepMinutes(),
            'cookMinutes' => $version->cookMinutes(),
            'servings' => $version->servings(),
            'difficulty' => $version->difficulty() ?? '',
            'ingredients' => array_map(static fn($ingredient): array => [
                'reference' => $ingredient->ingredientReference(),
                'quantity' => $ingredient->quantity() ?? '',
                'unit' => $ingredient->unit(),
                'preparation' => $ingredient->preparation() ?? '',
                'optional' => $ingredient->optional(),
            ], $version->ingredients()),
            'steps' => array_map(static fn($step): array => [
                'instruction' => $step->instruction(),
                'durationSeconds' => $step->durationSeconds() ?? '',
                'temperatureCelsius' => $step->temperatureCelsius() ?? '',
            ], $version->steps()),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function normalizePayload(array $input): array
    {
        $payload = [
            'title' => trim((string) ($input['title'] ?? '')),
            'slug' => trim((string) ($input['slug'] ?? '')),
            'ingredients' => [],
            'steps' => [],
        ];

        foreach (['description', 'difficulty'] as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if ('' !== $value) {
                $payload[$field] = $value;
            }
        }

        foreach (['prepMinutes', 'cookMinutes', 'servings'] as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if ('' !== $value) {
                $payload[$field] = (int) $value;
            }
        }

        $ingredients = is_array($input['ingredients'] ?? null) ? $input['ingredients'] : [];
        foreach ($ingredients as $ingredient) {
            if (!is_array($ingredient) || '' === trim((string) ($ingredient['reference'] ?? ''))) {
                continue;
            }

            $payload['ingredients'][] = [
                'reference' => trim((string) $ingredient['reference']),
                'quantity' => trim((string) ($ingredient['quantity'] ?? '')),
                'unit' => trim((string) ($ingredient['unit'] ?? 'unidad')) ?: 'unidad',
                'preparation' => trim((string) ($ingredient['preparation'] ?? '')),
                'optional' => !empty($ingredient['optional']),
            ];
        }

        $steps = is_array($input['steps'] ?? null) ? $input['steps'] : [];
        foreach ($steps as $step) {
            if (!is_array($step) || '' === trim((string) ($step['instruction'] ?? ''))) {
                continue;
            }

            $payload['steps'][] = [
                'instruction' => trim((string) $step['instruction']),
                'durationSeconds' => trim((string) ($step['durationSeconds'] ?? '')),
                'temperatureCelsius' => trim((string) ($step['temperatureCelsius'] ?? '')),
            ];
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveSlug(array $payload): Slug
    {
        $slug = (string) ($payload['slug'] ?? '');

        if ('' === $slug) {
            $slug = (new AsciiSlugger('es'))->slug((string) ($payload['title'] ?? ''))->lower()->toString();
        }

        return Slug::fromString($slug);
    }
}
