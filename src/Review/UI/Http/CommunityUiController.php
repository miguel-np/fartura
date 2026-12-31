<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use App\Review\Application\ModerationService;
use App\Review\Application\OpinionsClosed;
use App\Review\Application\Port\RecipeOpinionSettings;
use App\Review\Application\RecipeRatingService;
use App\Review\Application\UnavailableRecipeInteraction;
use App\Shared\Application\PersonalSpaceService;
use App\Shared\Application\ProductEventRecorder;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\LocalReturnPath;
use App\Shared\Security\PublicRecipeReadAccess;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

final class CommunityUiController extends AbstractController
{
    public function __construct(
        private readonly CommunityService $community,
        private readonly RecipeRatingService $ratings,
        private readonly RecipeOpinionSettings $opinionSettings,
        private readonly ModerationService $moderation,
        private readonly PublicRecipeReadAccess $recipeReadAccess,
        private readonly PersonalSpaceService $personalSpace,
        private readonly ProductEventRecorder $analytics,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route(path: ['es' => '/es/recetas/{recipeId}/favorito', 'gl' => '/gl/receitas/{recipeId}/favorito'], name: 'community_favorite_button', methods: ['GET'])]
    public function favoriteButton(string $recipeId, Request $request, #[CurrentUser] ?IdentifiableUserInterface $user): Response
    {
        if (!$this->recipeReadAccess->canRead($recipeId)) {
            throw $this->createNotFoundException();
        }

        return $this->render('community/_favorite_button.html.twig', [
            'recipe_id' => $recipeId,
            'return' => $this->safeReturnUrl($request->query->get('return')),
            'is_favorite' => null !== $user && $this->community->isFavorite($user->getUserId(), $recipeId),
        ]);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/favorito', 'gl' => '/gl/receitas/{recipeId}/favorito'], name: 'community_favorite_toggle', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function toggleFavorite(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('favorite_' . $recipeId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $added = $this->community->toggleFavorite($user->getUserId(), $recipeId);
        } catch (UnavailableRecipeInteraction) {
            $this->addFlash('error', 'community.recipe_unavailable');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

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
    public function reviews(string $recipeId, Request $request, #[CurrentUser] ?IdentifiableUserInterface $user): Response
    {
        if (!$this->recipeReadAccess->canRead($recipeId)) {
            throw $this->createNotFoundException();
        }

        $commentsEnabled = $this->opinionSettings->isOpen($recipeId);
        $myReviews = $commentsEnabled && null !== $user
            ? $this->community->myReviewsForRecipe($user->getUserId(), $recipeId)
            : [];
        $myReviewIds = [];
        foreach ($myReviews as $myReview) {
            $myReviewIds[$myReview['id']] = true;
        }

        $reviews = [];
        foreach ($commentsEnabled ? $this->community->approvedReviewsForRecipe($recipeId) : [] as $review) {
            if (!isset($myReviewIds[$review['id']])) {
                $reviews[] = $review;
            }
        }

        return $this->render('community/_reviews.html.twig', [
            'recipe_id' => $recipeId,
            'return' => $this->safeReturnUrl($request->query->get('return')),
            'reviews' => $reviews,
            'review_summary' => $this->community->reviewSummary($recipeId),
            'comments_enabled' => $commentsEnabled,
            'my_rating' => null !== $user ? $this->ratings->find($user->getUserId(), $recipeId) : null,
            'is_recipe_owner' => null !== $user && $this->community->isRecipeOwner($user->getUserId(), $recipeId),
            'my_reviews' => $myReviews,
            'embedded' => '1' === $request->query->get('embedded'),
        ]);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/valoracion', 'gl' => '/gl/receitas/{recipeId}/valoracion'], name: 'community_rating_save', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function saveRating(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('rating_' . $recipeId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = $request->request->getString('rating');
        try {
            $this->ratings->save($user->getUserId(), $recipeId, in_array($rating, ['1', '2', '3', '4', '5'], true) ? (int) $rating : 0);
            $this->addReviewFlash($request, 'success', 'community.rating_saved');
        } catch (UnavailableRecipeInteraction) {
            $this->addReviewFlash($request, 'error', 'community.recipe_unavailable');
        } catch (InvalidArgumentException) {
            $this->addReviewFlash($request, 'error', 'community.rating_invalid');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones', 'gl' => '/gl/receitas/{recipeId}/opinions'], name: 'community_review_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function addReview(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_' . $recipeId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = $this->legacyRating($request);
        $body = trim((string) $request->request->get('body', ''));

        if ('' === $body || mb_strlen($body) > 5000) {
            $this->addReviewFlash($request, 'error', '' === $body ? 'community.review_body_required' : 'community.review_body_too_long');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        try {
            $this->community->addReview(
                $user->getUserId(),
                $recipeId,
                $rating,
                $body,
            );
        } catch (OpinionsClosed) {
            $this->addReviewFlash($request, 'error', 'community.opinions_closed');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        } catch (UnavailableRecipeInteraction) {
            $this->addReviewFlash($request, 'error', 'community.recipe_unavailable');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        } catch (InvalidArgumentException) {
            $this->addReviewFlash($request, 'error', 'community.rating_invalid');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addReviewFlash($request, 'success', 'community.review_submitted');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones/{reviewId}/rechazar', 'gl' => '/gl/receitas/{recipeId}/opinions/{reviewId}/rexeitar'], name: 'community_review_reject', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function rejectReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_reject_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->rejectReviewAsRecipeOwner($user->getUserId(), $recipeId, $reviewId);
            $this->addReviewFlash($request, 'success', 'community.review_rejected');
        } catch (InvalidArgumentException) {
            $this->addReviewFlash($request, 'error', 'community.review_reject_forbidden');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones/{reviewId}/editar', 'gl' => '/gl/receitas/{recipeId}/opinions/{reviewId}/editar'], name: 'community_review_edit', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function editReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_edit_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $rating = $this->legacyRating($request);
        $body = trim((string) $request->request->get('body', ''));

        if ('' === $body || mb_strlen($body) > 5000) {
            $this->addReviewFlash($request, 'error', '' === $body ? 'community.review_body_required' : 'community.review_body_too_long');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        try {
            $this->community->updateReview(
                $user->getUserId(),
                $reviewId,
                $recipeId,
                $rating,
                $body,
            );
        } catch (OpinionsClosed) {
            $this->addReviewFlash($request, 'error', 'community.opinions_closed');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        } catch (UnavailableRecipeInteraction|InvalidArgumentException) {
            $this->addReviewFlash($request, 'error', 'community.review_edit_failed');

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addReviewFlash($request, 'success', 'community.review_edited');

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/recetas/{recipeId}/opiniones/{reviewId}/eliminar', 'gl' => '/gl/receitas/{recipeId}/opinions/{reviewId}/eliminar'], name: 'community_review_delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function deleteReview(string $recipeId, string $reviewId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('review_delete_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->deleteReview($user->getUserId(), $reviewId, $recipeId);
            $this->addReviewFlash($request, 'success', 'community.review_deleted');
        } catch (InvalidArgumentException) {
            $this->addReviewFlash($request, 'error', 'community.review_delete_failed');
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
            $this->addReviewFlash($request, 'error', new TranslatableMessage('report.failed', [], 'moderation'));

            return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
        }

        $this->addReviewFlash(
            $request,
            $result['created'] ? 'success' : 'error',
            new TranslatableMessage($result['created'] ? 'report.submitted' : 'report.duplicate', [], 'moderation'),
        );

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/favoritos', 'gl' => '/gl/favoritos'], name: 'community_favorites', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function favorites(Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $summary = $this->personalSpace->summary($user->getUserId());

        return $this->render('community/favorites.html.twig', [
            'favorites' => $this->community->listFavoriteRecipes($user->getUserId(), $request->getLocale(), $query),
            'collections' => $this->community->listCollectionsForRecipeManager($user->getUserId()),
            'query' => $query,
            'favorite_total' => $summary['favorites'],
        ]);
    }

    #[Route(path: ['es' => '/es/colecciones', 'gl' => '/gl/coleccions'], name: 'community_collections', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function collections(#[CurrentUser] IdentifiableUserInterface $user): Response
    {
        $collections = $this->community->listCollections($user->getUserId());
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
    public function createCollection(Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('collection', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->createCollection($user->getUserId(), (string) $request->request->get('name'));
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.collection_name_invalid');

            return $this->redirectToRoute('community_collections', [], 303);
        }

        $this->addFlash('success', 'community.collection_created');

        return $this->redirectToRoute('community_collections', [], 303);
    }

    #[Route(path: ['es' => '/es/colecciones/{collectionId}', 'gl' => '/gl/coleccions/{collectionId}'], name: 'community_collection_show', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function collectionShow(string $collectionId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        $collection = $this->community->getCollectionForUser($user->getUserId(), $collectionId, $request->getLocale());
        if (null === $collection) {
            throw $this->createNotFoundException();
        }

        return $this->render('community/collection_show.html.twig', [
            'collection' => $collection,
        ]);
    }

    #[Route(path: ['es' => '/es/colecciones/recetas', 'gl' => '/gl/coleccions/receitas'], name: 'community_collection_add', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function collectionAdd(Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        try {
            $collectionId = (string) $request->request->get('collection_id');
            if (!$this->isCsrfTokenValid('collection_item', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            $this->community->addRecipeToCollection(
                $user->getUserId(),
                $collectionId,
                (string) $request->request->get('recipe_id'),
            );
            $this->addFlash('success', 'community.collection_item_added');
        } catch (UnavailableRecipeInteraction) {
            $this->addFlash('error', 'community.recipe_unavailable');
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'community.collection_item_failed');
        }

        return $this->redirect($this->safeReturnUrl($request->request->get('_return')), 303);
    }

    #[Route(path: ['es' => '/es/colecciones/{collectionId}/recetas', 'gl' => '/gl/coleccions/{collectionId}/receitas'], name: 'community_collection_remove', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function collectionRemove(string $collectionId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('collection_item_' . $collectionId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->community->removeRecipeFromCollection(
                $user->getUserId(),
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
    public function profileReviews(Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        return $this->render('profile/reviews.html.twig', [
            'reviews' => $this->community->listUserReviews($user->getUserId(), $request->getLocale()),
        ]);
    }

    private function legacyRating(Request $request): ?int
    {
        if (!$request->request->has('rating')) {
            return null;
        }
        $value = $request->request->getString('rating');

        return in_array($value, ['1', '2', '3', '4', '5'], true) ? (int) $value : 0;
    }

    private function addReviewFlash(Request $request, string $type, string|TranslatableMessage $message): void
    {
        $target = $this->safeReturnUrl($request->request->get('_return'));
        $path = parse_url($target, PHP_URL_PATH);
        if (str_ends_with($target, '#community-reviews') && is_string($path)
            && 1 === preg_match('~^/(?:es/recetas|gl/receitas)/[^/?#]+$~D', $path)) {
            $type = 'review:' . $path . ':' . $type;
        }
        $this->addFlash($type, $message);
    }

    private function safeReturnUrl(mixed $return): string
    {
        return LocalReturnPath::sanitize($return);
    }
}
