<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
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
        private readonly RecipeLocalizationRepository $localizations,
        private readonly RecipeVersionFactory $versionFactory,
        private readonly RecipeLocalizationFactory $localizationFactory,
    ) {}

    #[Route(path: ['es' => '/es/editor/recetas', 'gl' => '/gl/editor/receitas'], name: 'editorial_recipe_list', methods: ['GET'])]
    public function list(#[CurrentUser] UserRecord $user): Response
    {
        $recipes = [];
        foreach ($this->recipes->findByAuthor($user->getUserId()) as $recipe) {
            $versions = $recipe->versions();
            $latest = [] === $versions ? null : $versions[count($versions) - 1];
            $translations = [];
            $spanishSlug = null;
            if (null !== $latest) {
                foreach (['es', 'gl'] as $locale) {
                    $translation = $this->localizations->findForVersionAndLocale($recipe->id(), $latest->versionNumber(), $locale);
                    $translations[$locale] = null !== $translation && $translation->isPublished();
                    if ('es' === $locale && null !== $translation && $translation->isPublished()) {
                        $spanishSlug = $translation->slug()->value();
                    }
                }
            }

            $recipes[] = [
                'id' => $recipe->id()->value(),
                'slug' => $recipe->slug()->value(),
                'title' => $latest?->title() ?? '(sin título)',
                'latest_status' => $latest?->status(),
                'published' => null !== $recipe->publishedVersion(),
                'translations' => $translations,
                'spanish_slug' => $spanishSlug,
                'version_editable' => null !== $latest && RecipeStatus::Draft === $latest->status(),
            ];
        }

        return $this->render('editorial/list.html.twig', ['recipes' => $recipes]);
    }

    #[Route(path: ['es' => '/es/editor/recetas/nueva', 'gl' => '/gl/editor/receitas/nova'], name: 'editorial_recipe_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] UserRecord $user): Response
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
        } catch (InvalidArgumentException) {
            return $this->render('editorial/new.html.twig', ['errors' => ['editorial.invalid_recipe'], 'old' => $payload], new Response('', 422));
        } catch (UniqueConstraintViolationException) {
            return $this->render('editorial/new.html.twig', ['errors' => ['editorial.slug_conflict'], 'old' => $payload], new Response('', 409));
        }

        $this->addFlash('success', 'editorial.draft_created');

        return $this->redirectToRoute('editorial_recipe_list', [], 303);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/traduccion/{locale}', 'gl' => '/gl/editor/receitas/{id}/traducion/{locale}'], name: 'editorial_recipe_translation', requirements: ['locale' => 'es|gl'], methods: ['GET', 'POST'])]
    public function translation(string $id, string $locale, Request $request, #[CurrentUser] UserRecord $user): Response
    {
        [$recipe, $version] = $this->ownedLatestVersion($id, $user);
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
    public function publishTranslation(string $id, string $locale, Request $request, #[CurrentUser] UserRecord $user): Response
    {
        if (null === $user->publicDisplayName()) {
            $this->addFlash('error', 'profile.name_required_before_publish');

            return $this->redirectToRoute('profile_edit', [], 303);
        }
        if (!$this->isCsrfTokenValid('editorial_translation_publish_' . $id . '_' . $locale, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        [$recipe, $version] = $this->ownedLatestVersion($id, $user);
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

    private function ownedLatestVersion(string $id, UserRecord $user): array
    {
        try {
            $recipe = $this->recipes->get(RecipeId::fromString($id));
        } catch (InvalidArgumentException) {
            return [null, null];
        }
        if (null === $recipe || $recipe->authorId() !== $user->getUserId()) {
            return [null, null];
        }
        $versions = $recipe->versions();

        return [$recipe, [] === $versions ? null : $versions[count($versions) - 1]];
    }

    /** @return array<string, mixed> */
    private function translationPayload(?RecipeLocalization $localization, Recipe $recipe, \App\Recipe\Domain\Model\RecipeVersion $version): array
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

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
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

    /** @param array<string, mixed> $input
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
        foreach (is_array($input['ingredients'] ?? null) ? $input['ingredients'] : [] as $ingredient) {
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
        foreach (is_array($input['steps'] ?? null) ? $input['steps'] : [] as $step) {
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

    /** @param array<string, mixed> $payload */
    private function resolveSlug(array $payload): Slug
    {
        $slug = (string) ($payload['slug'] ?? '');
        if ('' === $slug) {
            $slug = (new AsciiSlugger('es'))->slug((string) ($payload['title'] ?? ''))->lower()->toString();
        }

        return Slug::fromString($slug);
    }
}
