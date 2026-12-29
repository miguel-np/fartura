<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\UI\Http\View\LocalizedRecipeView;
use App\Recipe\UI\Http\View\RecipeStructuredData;
use App\Shared\Security\PublicContentVisibility;
use App\Shared\Security\PublicUserProfileReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use UnexpectedValueException;

final class PublicRecipeController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeLocalizationRepository $localizations,
        private readonly PublicUserProfileReader $publicUserProfiles,
        private readonly PublicContentVisibility $publicContentVisibility,
        private readonly HomeDiscoveryQuery $discovery,
        private readonly RecipeStructuredData $structuredData,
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
        try {
            $view = LocalizedRecipeView::from($localization, $version);
        } catch (UnexpectedValueException) {
            throw new NotFoundHttpException();
        }
        $coverImageUrl = null !== $recipe->coverMediaId()
            ? $this->generateUrl('recipe_cover_media', ['recipeId' => $recipe->id()->value(), 'variant' => 'large'], UrlGeneratorInterface::ABSOLUTE_URL)
            : null;
        $jsonLd = $this->structuredData->build($view, $canonical, $localization, $authorName, $coverImageUrl);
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

}
