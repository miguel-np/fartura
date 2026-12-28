<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\EditorialRecipeListQuery;
use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeSlugGenerator;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Exception\RecipeSlugConflict;
use App\Recipe\Domain\Exception\RecipeVersionConflict;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Application\AuthorEngagementReader;
use App\Shared\Security\PublicProfileUserInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_USER')]
final class EditorialUiController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeLocalizationRepository $localizations,
        private readonly RecipeVersionFactory $versionFactory,
        private readonly RecipeLocalizationFactory $localizationFactory,
        private readonly RecipeSlugGenerator $slugGenerator,
        private readonly EditorialRecipeListQuery $editorialRecipeList,
        private readonly AuthorEngagementReader $authorEngagementReport,
    ) {}

    #[Route(path: ['es' => '/es/editor/recetas', 'gl' => '/gl/editor/receitas'], name: 'editorial_recipe_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $status = (string) $request->query->get('status', '');
        $allowedStatuses = array_map(static fn(RecipeStatus $value): string => $value->value, RecipeStatus::cases());

        if (!in_array($status, $allowedStatuses, true)) {
            $status = '';
        }

        $isGlobalCatalog = $this->isGranted('ROLE_EDITOR');
        $allRecipes = $isGlobalCatalog
            ? $this->editorialRecipeList->findAll()
            : $this->editorialRecipeList->findByAuthor($user->getUserId());
        $periodEnd = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $authorEngagement = $this->authorEngagementReport->forAuthor(
            $user->getUserId(),
            $periodEnd->modify('-30 days'),
            $periodEnd,
        );

        $recipes = array_values(array_filter($allRecipes, static function ($recipe) use ($query, $status): bool {
            if ('' !== $status && $recipe->latest_status?->value !== $status) {
                return false;
            }

            if ('' === $query) {
                return true;
            }

            $haystack = mb_strtolower($recipe->title . ' ' . $recipe->slug);

            return str_contains($haystack, mb_strtolower($query));
        }));

        return $this->render('editorial/list.html.twig', [
            'recipes' => $recipes,
            'total_recipes' => count($allRecipes),
            'list_title_key' => $isGlobalCatalog ? 'editorial.all_recipes' : 'editorial.my_recipes',
            'query' => $query,
            'status' => $status,
            'author_engagement' => $authorEngagement,
            'engagement_days' => 30,
        ]);
    }

    #[Route(path: ['es' => '/es/editor/recetas/nueva', 'gl' => '/gl/editor/receitas/nova'], name: 'editorial_recipe_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        $request->attributes->set('fartura_editorial_nonce', base64_encode(random_bytes(24)));
        if (!$request->isMethod('POST')) {
            return $this->render('editorial/new.html.twig', ['errors' => [], 'old' => []]);
        }

        if (!$this->isCsrfTokenValid('editorial_recipe', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $payload = $this->normalizePayload($request->request->all());
        $publishImmediately = 'publish' === (string) $request->request->get('intent');

        if ($publishImmediately && ([] === $payload['ingredients'] || [] === $payload['steps'])) {
            return $this->render('editorial/new.html.twig', [
                'errors' => ['editorial.recipe_not_ready'],
                'old' => $payload,
            ], new Response('', 422));
        }

        try {
            $initialVersion = $this->versionFactory->draftVersion($payload);
            $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
            $recipe = Recipe::create(
                $recipeId,
                $this->resolveSlug($payload, $recipeId),
                $user->getUserId(),
                $initialVersion,
            );

            if ($publishImmediately) {
                $recipe->publishVersion($initialVersion->versionNumber());
                $this->recipes->publish($recipe, $initialVersion->versionNumber(), 'es');
            } else {
                $this->recipes->save($recipe);
            }
        } catch (RecipeSlugConflict) {
            return $this->render('editorial/new.html.twig', ['errors' => ['editorial.slug_conflict'], 'old' => $payload], new Response('', 409));
        } catch (InvalidArgumentException) {
            return $this->render('editorial/new.html.twig', ['errors' => ['editorial.invalid_recipe'], 'old' => $payload], new Response('', 422));
        } catch (UniqueConstraintViolationException) {
            return $this->render('editorial/new.html.twig', ['errors' => ['editorial.slug_conflict'], 'old' => $payload], new Response('', 409));
        }

        $this->addFlash('success', $publishImmediately ? 'editorial.recipe_published' : 'editorial.draft_created');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/editar', 'gl' => '/gl/editor/receitas/{id}/editar'], name: 'editorial_recipe_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        $request->attributes->set('fartura_editorial_nonce', base64_encode(random_bytes(24)));
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw $this->createNotFoundException('editorial.edit_not_found');
        }

        if (null === $recipe) {
            throw $this->createNotFoundException('editorial.edit_not_found');
        }

        if ($recipe->authorId() !== $user->getUserId() && !$this->isGranted('ROLE_EDITOR')) {
            throw $this->createAccessDeniedException('editorial.edit_forbidden');
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            throw $this->createNotFoundException('editorial.edit_not_found');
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
                'expected_version' => $latest->versionNumber(),
            ]);
        }

        if (!$this->isCsrfTokenValid('editorial_recipe_edit_' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $payload = $this->normalizePayload($request->request->all());
        $payload['slug'] = $recipe->slug()->value();
        $publishImmediately = 'publish' === (string) $request->request->get('intent');

        $expectedVersion = filter_var($request->request->get('expected_version'), FILTER_VALIDATE_INT);
        if (false === $expectedVersion || $expectedVersion !== $latest->versionNumber()) {
            return $this->render('editorial/new.html.twig', [
                'errors' => [],
                'old' => $payload,
                'edit_mode' => true,
                'version_conflict' => true,
                'expected_version' => $latest->versionNumber(),
                'current_version_url' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
            ], new Response('', 409));
        }

        if ($publishImmediately && ([] === $payload['ingredients'] || [] === $payload['steps'])) {
            return $this->render('editorial/new.html.twig', [
                'errors' => ['editorial.recipe_not_ready'],
                'old' => $payload,
                'edit_mode' => true,
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
                'expected_version' => $latest->versionNumber(),
            ], new Response('', 422));
        }

        try {
            $newVersion = $this->versionFactory->draftVersion($payload, $latest->versionNumber() + 1);
            $recipe->addVersion($newVersion);
            $this->recipes->saveNewVersion($recipe, $latest->versionNumber());

            if ($publishImmediately) {
                $recipe->publishVersion($newVersion->versionNumber());
                $this->recipes->publish($recipe, $newVersion->versionNumber(), 'es');
            }
        } catch (RecipeVersionConflict $exception) {
            return $this->render('editorial/new.html.twig', [
                'errors' => [],
                'old' => $payload,
                'edit_mode' => true,
                'version_conflict' => true,
                'expected_version' => $exception->currentVersion,
                'current_version_url' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
            ], new Response('', 409));
        } catch (InvalidArgumentException $exception) {
            return $this->render('editorial/new.html.twig', [
                'errors' => ['editorial.invalid_recipe'],
                'old' => $payload,
                'edit_mode' => true,
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
                'expected_version' => $latest->versionNumber(),
            ], new Response('', 422));
        } catch (UniqueConstraintViolationException) {
            return $this->render('editorial/new.html.twig', [
                'errors' => ['editorial.publish_conflict'],
                'old' => $payload,
                'edit_mode' => true,
                'form_action' => $this->generateUrl('editorial_recipe_edit', ['id' => $id]),
                'form_token_id' => 'editorial_recipe_edit_' . $id,
                'expected_version' => $latest->versionNumber(),
            ], new Response('', 409));
        }

        $this->addFlash('success', $publishImmediately ? 'editorial.recipe_published' : 'editorial.version_saved');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/eliminar', 'gl' => '/gl/editor/receitas/{id}/eliminar'], name: 'editorial_recipe_delete', methods: ['POST'])]
    public function delete(string $id, Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('editorial_recipe_delete_' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw $this->createNotFoundException();
        }

        if (null === $recipe) {
            throw $this->createNotFoundException();
        }

        if ($recipe->authorId() !== $user->getUserId()) {
            throw $this->createAccessDeniedException('Only the author can delete this recipe.');
        }

        if (!$this->recipes->softDelete($recipe->id(), $user->getUserId())) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', 'editorial.recipe_deleted');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/publicar', 'gl' => '/gl/editor/receitas/{id}/publicar'], name: 'editorial_recipe_publish', methods: ['POST'])]
    public function publish(string $id, Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('editorial_recipe_publish', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            throw $this->createNotFoundException('editorial.edit_not_found');
        }

        if (null === $recipe) {
            throw $this->createNotFoundException('editorial.edit_not_found');
        }

        if ($recipe->authorId() !== $user->getUserId() && !$this->isGranted('ROLE_EDITOR')) {
            throw $this->createAccessDeniedException('editorial.edit_forbidden');
        }

        $versions = $recipe->versions();
        if ([] === $versions) {
            $this->addFlash('error', 'editorial.recipe_no_versions');

            return $this->redirectToRoute('editorial_recipe_list', [], 303);
        }

        $latest = $versions[count($versions) - 1];

        try {
            $recipe->publishVersion($latest->versionNumber());
            $this->recipes->publish($recipe, $latest->versionNumber(), 'es');
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'editorial.recipe_not_ready');

            return $this->redirectToRoute('editorial_recipe_list', [], 303);
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('error', 'editorial.publish_conflict');

            return $this->redirectToRoute('editorial_recipe_list', [], 303);
        }

        $this->addFlash('success', 'editorial.recipe_published');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/traduccion/{locale}', 'gl' => '/gl/editor/receitas/{id}/traducion/{locale}'], name: 'editorial_recipe_translation', requirements: ['locale' => 'es|gl'], methods: ['GET', 'POST'])]
    public function translation(string $id, string $locale, Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        [$recipe, $version] = $this->manageableLatestVersion($id, $user);
        if (null === $recipe || null === $version) {
            throw $this->createNotFoundException();
        }
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw $this->createNotFoundException();
        }

        $saved = $this->localizations->findForVersionAndLocale($recipe->id(), $version->versionNumber(), $locale);
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('editorial_translation_' . $id . '_' . $locale, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            if (null !== $saved && $saved->isPublished()) {
                $this->addFlash('error', 'editorial.published_translation_readonly');

                return $this->redirectToRoute('editorial_recipe_translation', ['id' => $id, 'locale' => $locale], 303);
            }

            $payload = $this->normalizeTranslationPayload($request->request->all());
            try {
                $this->localizations->save($this->localizationFactory->create($recipe, $version, $locale, $payload));
            } catch (RecipeSlugConflict) {
                return $this->render('editorial/translation.html.twig', [
                    'recipe_id' => $id,
                    'locale' => $locale,
                    'translation' => $payload,
                    'published' => false,
                    'errors' => ['editorial.slug_conflict'],
                ], new Response('', 409));
            } catch (InvalidArgumentException) {
                return $this->render('editorial/translation.html.twig', [
                    'recipe_id' => $id,
                    'locale' => $locale,
                    'translation' => $payload,
                    'published' => false,
                    'errors' => ['editorial.translation_invalid'],
                ], new Response('', 422));
            } catch (UniqueConstraintViolationException) {
                return $this->render('editorial/translation.html.twig', [
                    'recipe_id' => $id,
                    'locale' => $locale,
                    'translation' => $payload,
                    'published' => false,
                    'errors' => ['editorial.slug_conflict'],
                ], new Response('', 409));
            }
            $this->addFlash('success', 'editorial.translation_saved');

            return $this->redirectToRoute('editorial_recipe_translation', ['id' => $id, 'locale' => $locale], 303);
        }

        return $this->render('editorial/translation.html.twig', [
            'recipe_id' => $id,
            'locale' => $locale,
            'translation' => $this->translationPayload($saved, $recipe, $version),
            'published' => null !== $saved && $saved->isPublished(),
            'errors' => [],
        ]);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/traduccion/{locale}/publicar', 'gl' => '/gl/editor/receitas/{id}/traducion/{locale}/publicar'], name: 'editorial_recipe_translation_publish', requirements: ['locale' => 'es|gl'], methods: ['POST'])]
    public function publishTranslation(string $id, string $locale, Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        if (null === $user->publicDisplayName()) {
            $this->addFlash('error', 'profile.name_required_before_publish');

            return $this->redirectToRoute('profile_edit', [], 303);
        }
        if (!$this->isCsrfTokenValid('editorial_translation_publish_' . $id . '_' . $locale, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        [$recipe, $version] = $this->manageableLatestVersion($id, $user);
        if (null === $recipe || null === $version || !in_array($locale, ['es', 'gl'], true)) {
            throw $this->createNotFoundException();
        }

        try {
            if (RecipeStatus::Draft === $version->status()) {
                $recipe->publishVersion($version->versionNumber());
            } elseif (RecipeStatus::Published !== $version->status()) {
                throw new InvalidArgumentException('Only the current recipe version can be published.');
            }
            $this->recipes->publish($recipe, $version->versionNumber(), $locale);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'editorial.translation_not_ready');

            return $this->redirectToRoute('editorial_recipe_translation', ['id' => $id, 'locale' => $locale], 303);
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('error', 'editorial.slug_conflict');

            return $this->redirectToRoute('editorial_recipe_translation', ['id' => $id, 'locale' => $locale], 303);
        }

        $this->addFlash('success', 'editorial.translation_published');

        return $this->redirectToRoute('editorial_recipe_translation', ['id' => $id, 'locale' => $locale], 303);
    }

    /** @return array{?Recipe, ?RecipeVersion} */
    private function manageableLatestVersion(string $id, PublicProfileUserInterface $user): array
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            return [null, null];
        }
        if (null === $recipe || ($recipe->authorId() !== $user->getUserId() && !$this->isGranted('ROLE_EDITOR'))) {
            return [null, null];
        }
        $versions = $recipe->versions();

        return [$recipe, [] === $versions ? null : $versions[count($versions) - 1]];
    }

    /** @return array<string, mixed> */
    private function translationPayload(?RecipeLocalization $localization, Recipe $recipe, RecipeVersion $version): array
    {
        $ingredients = [];
        $textByPosition = [];
        foreach ($localization?->ingredientText() ?? [] as $text) {
            $textByPosition[$text['position']] = $text;
        }
        foreach ($version->ingredients() as $ingredient) {
            $text = $textByPosition[$ingredient->position()] ?? null;
            $ingredients[] = ['reference' => $text['reference'] ?? '', 'preparation' => $text['preparation'] ?? ''];
        }
        $steps = [];
        $stepByPosition = [];
        foreach ($localization?->stepText() ?? [] as $text) {
            $stepByPosition[$text['position']] = $text['instruction'];
        }
        foreach ($version->steps() as $step) {
            $steps[] = ['instruction' => $stepByPosition[$step->position()] ?? ''];
        }

        return [
            'title' => $localization?->title() ?? '',
            'slug' => $localization?->slug()->value() ?? $recipe->slug()->value(),
            'description' => $localization?->description() ?? '',
            'ingredients' => $ingredients,
            'steps' => $steps,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function normalizeTranslationPayload(array $input): array
    {
        $payload = [
            'title' => trim((string) ($input['title'] ?? '')),
            'slug' => trim((string) ($input['slug'] ?? '')),
            'description' => trim((string) ($input['description'] ?? '')),
            'ingredients' => [],
            'steps' => [],
        ];
        foreach (is_array($input['ingredients'] ?? null) ? $input['ingredients'] : [] as $ingredient) {
            $payload['ingredients'][] = [
                'reference' => trim((string) ($ingredient['reference'] ?? '')),
                'preparation' => trim((string) ($ingredient['preparation'] ?? '')),
            ];
        }
        foreach (is_array($input['steps'] ?? null) ? $input['steps'] : [] as $step) {
            $payload['steps'][] = ['instruction' => trim((string) ($step['instruction'] ?? ''))];
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFromVersion(RecipeVersion $version, string $slug): array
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
    private function resolveSlug(array $payload, RecipeId $recipeId): Slug
    {
        return $this->slugGenerator->generate((string) ($payload['title'] ?? ''), 'es', $recipeId);
    }
}
