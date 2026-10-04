<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class LegacyHtmlRedirectController extends AbstractController
{
    public function __construct(private readonly RecipeLocalizationRepository $localizations) {}

    #[Route('/', name: 'legacy_home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute('home', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/receitas/{slug}', name: 'legacy_recipe', methods: ['GET'])]
    public function recipe(string $slug): Response
    {
        $localization = $this->localizations->findPublishedBySlug('es', $slug);
        $currentSlug = $localization?->slug()->value() ?? $this->localizations->currentPublishedSlugForAlias('es', $slug);
        if (null === $currentSlug) {
            throw new NotFoundHttpException();
        }

        return $this->redirectToRoute('recipe_public', ['_locale' => 'es', 'slug' => $currentSlug], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/buscar', name: 'legacy_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        return $this->redirectToRoute('search_recipes', ['_locale' => 'es', '_query' => $request->query->all()], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/registro', name: 'legacy_registration', methods: ['GET'])]
    public function registration(): Response
    {
        return $this->redirectToRoute('app_register', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/login', name: 'legacy_login', methods: ['GET'])]
    public function login(): Response
    {
        return $this->redirectToRoute('app_login', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/logout', name: 'legacy_logout', methods: ['GET'])]
    public function logout(): Response
    {
        return $this->redirectToRoute('app_logout', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/admin', name: 'legacy_admin', methods: ['GET'])]
    public function admin(): Response
    {
        return $this->redirectToRoute('admin_dashboard', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/admin/opiniones', name: 'legacy_admin_reviews', methods: ['GET'])]
    public function adminReviews(): Response
    {
        return $this->redirectToRoute('admin_review_queue', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/favoritos', name: 'legacy_favorites', methods: ['GET'])]
    public function favorites(): Response
    {
        return $this->redirectToRoute('community_favorites', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/colecciones', name: 'legacy_collections', methods: ['GET'])]
    public function collections(): Response
    {
        return $this->redirectToRoute('community_collections', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/editor/recetas', name: 'legacy_editorial_list', methods: ['GET'])]
    public function editorialList(): Response
    {
        return $this->redirectToRoute('editorial_recipe_list', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/editor/recetas/nueva', name: 'legacy_editorial_new', methods: ['GET'])]
    public function editorialNew(): Response
    {
        return $this->redirectToRoute('editorial_recipe_new', ['_locale' => 'es'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/recetas/{recipeId}/favorito', name: 'legacy_favorite_button', methods: ['GET'])]
    public function favoriteButton(string $recipeId): Response
    {
        return $this->redirectToRoute('community_favorite_button', ['_locale' => 'es', 'recipeId' => $recipeId], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/recetas/{recipeId}/opiniones', name: 'legacy_reviews', methods: ['GET'])]
    public function reviews(string $recipeId, Request $request): Response
    {
        return $this->redirectToRoute('community_reviews', ['_locale' => 'es', 'recipeId' => $recipeId, '_query' => $request->query->all()], Response::HTTP_MOVED_PERMANENTLY);
    }
}
