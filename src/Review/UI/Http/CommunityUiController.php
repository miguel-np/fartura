<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use App\Review\Application\ModerationService;
use App\Shared\Application\PersonalSpaceService;
use App\Shared\Application\ProductEventRecorder;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\PublicRecipeReadAccess;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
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
        private readonly ModerationService $moderation,
        private readonly PublicRecipeReadAccess $recipeReadAccess,
        private readonly PersonalSpaceService $personalSpace,
        private readonly ProductEventRecorder $analytics,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route(path: ['es' => '/es/recetas/{recipeId}/favorito', 'gl' => '/gl/receitas/{recipeId}/favorito'], name: 'community_favorite_button', methods: ['GET'])]
    public function favoriteButton(string $recipeId, Request $request, #[CurrentUser] ?UserInterface $user): Response
    {
        if (!$this->recipeReadAccess->canRead($recipeId)) {
            throw $this->createNotFoundException();
        }

        return $this->render('community/_favorite_button.html.twig', [
            'recipe_id' => $recipeId,
            'return' => $this->safeReturnUrl($request->query->get('return')),
            'is_favorite' => null !== $user && $this->community->isFavorite($user->getUserIdentifier(), $recipeId),
        ]);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/favorito', 'gl' => '/gl/receitas/{recipeId}/favorito'], name: 'community_favorite_toggle', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function toggleFavorite(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('favorite_' . $recipeId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $added = $this->community->toggleFavorite($user->getUserIdentifier(), $recipeId);

        $session = $request->getSession();
        if (!$session->isStarted()) {
            $session->start();
        }

        $eventName = $added ? 'favorite_added' : 'favorite_removed';
        try {
            $this->analytics->record(
                $eventName,
                $session->getId(),
                $user->getUserId(),
                ['recipe_id' => $recipeId, 'locale' => $request->getLocale()],
            );
        } catch (\Throwable $exception) {
            // Analytics must never turn a successful favorite change into a failed user action.
            $this->logger->warning('Unable to record a favorite engagement event.', [
                'event_name' => $eventName,
                'error_class' => $exception::class,
            ]);
        }

        $this->addFlash('success', $added ? 'community.favorite_added' : 'community.favorite_removed');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones', 'gl' => '/gl/receitas/{recipeId}/opinions'], name: 'community_reviews', methods: ['GET'])]
    public function reviews(string $recipeId, Request $request, #[CurrentUser] ?UserInterface $user): Response
    {
        if (!$this->recipeReadAccess->canRead($recipeId)) {
            throw $this->createNotFoundException();
        }

        $myReviews = null !== $user
            ? $this->community->myReviewsForRecipe($user->getUserIdentifier(), $recipeId)
            : [];
        $myReviewIds = [];
        foreach ($myReviews as $myReview) {
            $myReviewIds[$myReview['id']] = true;
        }

        $reviews = [];
        foreach ($this->community->approvedReviewsForRecipe($recipeId) as $review) {
            if (!isset($myReviewIds[$review['id']])) {
                $reviews[] = $review;
            }
        }

        return $this->render('community/_reviews.html.twig', [
            'recipe_id' => $recipeId,
            'return' => $this->safeReturnUrl($request->query->get('return')),
            'reviews' => $reviews,
            'review_summary' => $this->community->reviewSummary($recipeId),
            'is_recipe_owner' => null !== $user && $this->community->isRecipeOwner($user->getUserIdentifier(), $recipeId),
            'my_reviews' => $myReviews,
        ]);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones', 'gl' => '/gl/receitas/{recipeId}/opinions'], name: 'community_review_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function addReview(string $recipeId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_' . $recipeId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = (int) $request->request->get('rating', 0);
        $body = trim((string) $request->request->get('body', ''));

        if ('' === $body || mb_strlen($body) > 5000) {
            $this->addFlash('error', '' === $body ? 'community.review_body_required' : 'community.review_body_too_long');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        try {
            $this->community->addReview(
                $user->getUserIdentifier(),
                $recipeId,
                $rating,
                $body,
            );
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.rating_invalid');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addFlash('success', 'community.review_submitted');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones/{reviewId}/rechazar', 'gl' => '/gl/receitas/{recipeId}/opinions/{reviewId}/rexeitar'], name: 'community_review_reject', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function rejectReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_reject_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->rejectReviewAsRecipeOwner($user->getUserIdentifier(), $recipeId, $reviewId);
            $this->addFlash('success', 'community.review_rejected');
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.review_reject_forbidden');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones/{reviewId}/editar', 'gl' => '/gl/receitas/{recipeId}/opinions/{reviewId}/editar'], name: 'community_review_edit', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function editReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_edit_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = (int) $request->request->get('rating', 0);
        $body = trim((string) $request->request->get('body', ''));

        if ('' === $body || mb_strlen($body) > 5000) {
            $this->addFlash('error', '' === $body ? 'community.review_body_required' : 'community.review_body_too_long');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        try {
            $this->community->updateReview(
                $user->getUserIdentifier(),
                $reviewId,
                $recipeId,
                $rating,
                $body,
            );
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.review_edit_failed');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addFlash('success', 'community.review_edited');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones/{reviewId}/eliminar', 'gl' => '/gl/receitas/{recipeId}/opinions/{reviewId}/eliminar'], name: 'community_review_delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function deleteReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_delete_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->deleteReview($user->getUserIdentifier(), $reviewId, $recipeId);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.review_delete_failed');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/denunciar/{targetType}/{targetId}', 'gl' => '/gl/denunciar/{targetType}/{targetId}'], name: 'community_report', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function report(string $targetType, string $targetId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('report_' . $targetType . '_' . $targetId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $result = $this->moderation->createReport(
                $user->getUserId(),
                $targetType,
                $targetId,
                (string) $request->request->get('reason', ''),
            );
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'moderation.report.failed');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addFlash(
            $result['created'] ? 'success' : 'error',
            $result['created'] ? 'moderation.report.submitted' : 'moderation.report.duplicate',
        );

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/favoritos', 'gl' => '/gl/favoritos'], name: 'community_favorites', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function favorites(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $summary = $this->personalSpace->summary($user->getUserIdentifier());

        return $this->render('community/favorites.html.twig', [
            'favorites' => $this->community->listFavoriteRecipes($user->getUserIdentifier(), $request->getLocale(), $query),
            'collections' => $this->community->listCollectionsForRecipeManager($user->getUserIdentifier()),
            'query' => $query,
            'favorite_total' => $summary['favorites'],
        ]);
    }

    #[Route(path: ['es' => '/es/colecciones', 'gl' => '/gl/coleccions'], name: 'community_collections', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function collections(#[CurrentUser] UserInterface $user): Response
    {
        $collections = $this->community->listCollections($user->getUserIdentifier());
        $totalCollectionItems = array_sum(array_map(
            static fn(array $collection): int => (int) $collection['item_count'],
            $collections,
        ));

        return $this->render('community/collections.html.twig', [
            'collections' => $collections,
            'total_collection_items' => $totalCollectionItems,
        ]);
    }

    #[Route(path: ['es' => '/es/colecciones', 'gl' => '/gl/coleccions'], name: 'community_collection_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function createCollection(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('collection', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->createCollection($user->getUserIdentifier(), (string) $request->request->get('name'));
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.collection_name_invalid');

            return $this->redirectToRoute('community_collections', [], 303);
        }

        $this->addFlash('success', 'community.collection_created');

        return $this->redirectToRoute('community_collections', [], 303);
    }

    #[Route(path: ['es' => '/es/colecciones/{collectionId}', 'gl' => '/gl/coleccions/{collectionId}'], name: 'community_collection_show', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function collectionShow(string $collectionId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $collection = $this->community->getCollectionForUser($user->getUserIdentifier(), $collectionId, $request->getLocale());
        if (null === $collection) {
            throw $this->createNotFoundException();
        }

        return $this->render('community/collection_show.html.twig', [
            'collection' => $collection,
        ]);
    }

    #[Route(path: ['es' => '/es/colecciones/recetas', 'gl' => '/gl/coleccions/receitas'], name: 'community_collection_add', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function collectionAdd(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        try {
            $collectionId = (string) $request->request->get('collection_id');
            if (!$this->isCsrfTokenValid('collection_item', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            $this->community->addRecipeToCollection(
                $user->getUserIdentifier(),
                $collectionId,
                (string) $request->request->get('recipe_id'),
            );
            $this->addFlash('success', 'community.collection_item_added');
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.collection_item_failed');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/colecciones/{collectionId}/recetas', 'gl' => '/gl/coleccions/{collectionId}/receitas'], name: 'community_collection_remove', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function collectionRemove(string $collectionId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('collection_item_' . $collectionId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->removeRecipeFromCollection(
                $user->getUserIdentifier(),
                $collectionId,
                (string) $request->request->get('recipe_id'),
            );
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.collection_item_failed');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/perfil/opiniones', 'gl' => '/gl/perfil/opinions'], name: 'profile_reviews', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function profileReviews(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        return $this->render('profile/reviews.html.twig', [
            'reviews' => $this->community->listUserReviews($user->getUserIdentifier(), $request->getLocale()),
        ]);
    }

    private function safeReturnUrl(mixed $return): string
    {
        $return = is_string($return) ? $return : '';

        return str_starts_with($return, '/') && !str_starts_with($return, '//') ? $return : '/';
    }
}
