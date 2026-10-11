<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\PublicContentVisibility;
use App\Shared\Security\PublicUserProfileReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PublicRecipeController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeLocalizationRepository $localizations,
        private readonly PublicUserProfileReader $publicUserProfiles,
        private readonly PublicContentVisibility $publicContentVisibility,
        private readonly HomeDiscoveryQuery $discovery,
    ) {}

    #[Route(path: ['es' => '/es/recetas/{slug}', 'gl' => '/gl/receitas/{slug}'], name: 'recipe_public', methods: ['GET'])]
    public function __invoke(string $slug, Request $request): Response
    {
        $locale = $request->getLocale();
        $contentLocale = $request->query->get('content_locale');
        $contentLocale = is_string($contentLocale) && '' !== $contentLocale ? $contentLocale : null;

        if (null !== $contentLocale && !in_array($contentLocale, ['es', 'gl'], true)) {
            throw new NotFoundHttpException();
        }

        $localization = $this->localizations->findPublishedBySlugForAccess($locale, $slug, $contentLocale);

        if (null === $localization) {
            $aliasLocale = $contentLocale ?? $locale;
            $currentSlug = $this->localizations->currentPublishedSlugForAlias($aliasLocale, $slug);
            if (null !== $currentSlug) {
                $params = ['_locale' => $locale, 'slug' => $currentSlug];
                if (null !== $contentLocale) {
                    $params['content_locale'] = $contentLocale;
                }

                return $this->redirectToRoute('recipe_public', $params, Response::HTTP_MOVED_PERMANENTLY);
            }

            throw new NotFoundHttpException();
        }

        $recipe = $this->recipes->get($localization->recipeId());
        $version = $recipe?->publishedVersion();
        if (null === $recipe || null === $version || $version->versionNumber() !== $localization->versionNumber()) {
            throw new NotFoundHttpException();
        }

        if (!$this->publicContentVisibility->isVisible('recipe', $recipe->id()->value())) {
            throw new NotFoundHttpException();
        }

        $url = fn(string $targetLocale, string $targetSlug): string => $this->generateUrl(
            'recipe_public',
            ['_locale' => $targetLocale, 'slug' => $targetSlug],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $canonical = $url($localization->locale(), $localization->slug()->value());
        $translations = $this->localizations->findPublishedTranslationsForRecipe($recipe->id(), $version->versionNumber());
        $alternates = [];
        foreach ($translations as $translationLocale => $translation) {
            $alternates[$translationLocale] = $url($translationLocale, $translation->slug()->value());
        }

        $authorName = $this->publicUserProfiles->publicDisplayNameFor($recipe->authorId());
        $authorProfileAvailable = $this->publicUserProfiles->publicProfileAvailableFor($recipe->authorId());
        $view = $this->localizedView($localization, $version);
        $coverImageUrl = null !== $recipe->coverMediaId()
            ? $this->generateUrl('recipe_cover_media', ['recipeId' => $recipe->id()->value(), 'variant' => 'large'], UrlGeneratorInterface::ABSOLUTE_URL)
            : null;
        $jsonLd = $this->recipeJsonLd($view, $canonical, $localization, $authorName, $coverImageUrl);
        $relatedRecipes = $this->discovery->related($request->getLocale(), $recipe->id()->value());

        return $this->render('recipe/show.html.twig', [
            'recipe' => $view,
            'recipe_id' => $recipe->id()->value(),
            'recipe_locale' => $localization->locale(),
            'canonical' => $canonical,
            'alternates' => $alternates,
            'author_name' => $authorName,
            'author_profile_available' => $authorProfileAvailable,
            'recipe_author_id' => $recipe->authorId(),
            'json_ld' => json_encode($jsonLd, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'related_recipes' => $relatedRecipes,
            'cover_image_url' => $coverImageUrl,
        ]);
    }

    /** @return array<string, mixed> */
    private function localizedView(RecipeLocalization $localization, RecipeVersion $version): array
    {
        $ingredientTranslations = [];
        foreach ($localization->ingredientText() as $ingredient) {
            $ingredientTranslations[$ingredient['position']] = $ingredient;
        }
        $ingredients = [];
        foreach ($version->ingredients() as $ingredient) {
            $text = $ingredientTranslations[$ingredient->position()] ?? null;
            if (null === $text) {
                throw new NotFoundHttpException();
            }
            $ingredients[] = [
                'reference' => $text['reference'],
                'quantity' => $ingredient->quantity(),
                'unit' => $ingredient->unit(),
                'preparation' => $text['preparation'],
                'optional' => $ingredient->optional(),
            ];
        }

        $stepTranslations = [];
        foreach ($localization->stepText() as $step) {
            $stepTranslations[$step['position']] = $step['instruction'];
        }
        $steps = [];
        foreach ($version->steps() as $step) {
            if (!isset($stepTranslations[$step->position()])) {
                throw new NotFoundHttpException();
            }
            $steps[] = [
                'instruction' => $stepTranslations[$step->position()],
                'durationSeconds' => $step->durationSeconds(),
                'temperatureCelsius' => $step->temperatureCelsius(),
            ];
        }

        return [
            'title' => $localization->title(),
            'description' => $localization->description(),
            'prepMinutes' => $version->prepMinutes(),
            'cookMinutes' => $version->cookMinutes(),
            'servings' => $version->servings(),
            'difficulty' => $version->difficulty(),
            'ingredients' => $ingredients,
            'steps' => $steps,
        ];
    }

    /** @param array<string, mixed> $recipe
     * @return array<string, mixed>
     */
    private function recipeJsonLd(array $recipe, string $canonical, RecipeLocalization $localization, ?string $authorName, ?string $coverImageUrl): array
    {
        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $recipe['title'],
            'description' => $recipe['description'],
            'url' => $canonical,
            'recipeYield' => null === $recipe['servings'] ? null : (string) $recipe['servings'],
            'totalTime' => $this->isoDuration(($recipe['prepMinutes'] ?? 0) + ($recipe['cookMinutes'] ?? 0)),
            'recipeIngredient' => array_map(
                static fn(array $ingredient): string => trim(($ingredient['quantity'] ?? '') . ' ' . $ingredient['unit'] . ' ' . $ingredient['reference']),
                $recipe['ingredients'],
            ),
            'recipeInstructions' => array_map(
                static fn(array $step, int|string $index): array => [
                    '@type' => 'HowToStep',
                    'position' => (int) $index + 1,
                    'text' => $step['instruction'],
                ],
                $recipe['steps'],
                array_keys($recipe['steps']),
            ),
        ];

        if (null !== $authorName && '' !== trim($authorName)) {
            $jsonLd['author'] = ['@type' => 'Person', 'name' => $authorName];
        }
        if (null !== $coverImageUrl) {
            $jsonLd['image'] = [$coverImageUrl];
        }
        if (null !== $localization->publishedAt()) {
            $jsonLd['datePublished'] = $localization->publishedAt()->format(DATE_ATOM);
        }
        if (null !== $localization->modifiedAt()) {
            $jsonLd['dateModified'] = $localization->modifiedAt()->format(DATE_ATOM);
        }

        return $jsonLd;
    }

    private function isoDuration(int $minutes): ?string
    {
        return $minutes > 0 ? 'PT' . $minutes . 'M' : null;
    }
}
