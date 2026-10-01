<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class CommunityUiController extends AbstractController
{
    public function __construct(
        private readonly CommunityService $community,
    ) {}

    #[Route('/recetas/{recipeId}/favorito', name: 'community_favorite_button', methods: ['GET'])]
    public function favoriteButton(string $recipeId, Request $request, #[CurrentUser] ?UserInterface $user): Response
    {
        return $this->render('community/_favorite_button.html.twig', [
            'recipe_id' => $recipeId,
            'return' => $this->safeReturnUrl($request->query->get('return')),
            'is_favorite' => null !== $user && $this->community->isFavorite($user->getUserIdentifier(), $recipeId),
        ]);
    }

    #[Route('/recetas/{recipeId}/favorito', name: 'community_favorite_toggle', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function toggleFavorite(string $recipeId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('favorite_' . $recipeId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $added = $this->community->toggleFavorite($user->getUserIdentifier(), $recipeId);
        $this->addFlash('success', $added ? 'Receta guardada en tus favoritos.' : 'Receta eliminada de tus favoritos.');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route('/recetas/{recipeId}/opiniones', name: 'community_reviews', methods: ['GET'])]
    public function reviews(string $recipeId, Request $request, #[CurrentUser] ?UserInterface $user): Response
    {
        return $this->render('community/_reviews.html.twig', [
            'recipe_id' => $recipeId,
            'return' => $this->safeReturnUrl($request->query->get('return')),
            'reviews' => $this->community->approvedReviewsForRecipe($recipeId),
            'my_reviews' => null !== $user
                ? $this->community->myReviewsForRecipe($user->getUserIdentifier(), $recipeId)
                : [],
        ]);
    }

    #[Route('/recetas/{recipeId}/opiniones', name: 'community_review_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function addReview(string $recipeId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_' . $recipeId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = (int) $request->request->get('rating', 0);
        $body = trim((string) $request->request->get('body', ''));

        try {
            $this->community->addReview(
                $user->getUserIdentifier(),
                $recipeId,
                $rating,
                '' === $body ? null : $body,
            );
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'La valoración debe estar entre 1 y 5.');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addFlash('success', 'Gracias por tu opinión. Se publicará cuando pase la moderación.');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }


    #[Route('/recetas/{recipeId}/opiniones/{reviewId}/editar', name: 'community_review_edit', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function editReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_edit_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = (int) $request->request->get('rating', 0);
        $body = trim((string) $request->request->get('body', ''));

        try {
            $this->community->updateReview(
                $user->getUserIdentifier(),
                $reviewId,
                $recipeId,
                $rating,
                '' === $body ? null : $body,
            );
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'No se ha podido modificar la opinión.');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addFlash('success', 'Opinión modificada y enviada de nuevo a moderación.');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route('/recetas/{recipeId}/opiniones/{reviewId}/eliminar', name: 'community_review_delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function deleteReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_delete_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->deleteReview($user->getUserIdentifier(), $reviewId, $recipeId);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'No se ha podido eliminar la opinión.');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route('/favoritos', name: 'community_favorites', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function favorites(#[CurrentUser] UserInterface $user): Response
    {
        return $this->render('community/favorites.html.twig', [
            'favorites' => $this->community->listFavoriteRecipes($user->getUserIdentifier()),
        ]);
    }

    #[Route('/colecciones', name: 'community_collections', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function collections(#[CurrentUser] UserInterface $user): Response
    {
        return $this->render('community/collections.html.twig', [
            'collections' => $this->community->listCollections($user->getUserIdentifier()),
        ]);
    }

    #[Route('/colecciones', name: 'community_collection_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function createCollection(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('collection', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $name = trim((string) $request->request->get('name'));

        if ('' === $name || mb_strlen($name) > 120) {
            $this->addFlash('error', 'El nombre de la colección es obligatorio y no puede superar los 120 caracteres.');

            return $this->redirectToRoute('community_collections', [], 303);
        }

        $this->community->createCollection($user->getUserIdentifier(), $name);
        $this->addFlash('success', 'Colección creada.');

        return $this->redirectToRoute('community_collections', [], 303);
    }

    private function safeReturnUrl(mixed $return): string
    {
        $return = is_string($return) ? $return : '';

        return str_starts_with($return, '/') && !str_starts_with($return, '//') ? $return : '/';
    }
}
