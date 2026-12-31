<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use App\Review\Application\ModerationService;
use App\Review\Application\OpinionsClosed;
use App\Review\Application\RecipeRatingService;
use App\Review\Application\UnavailableRecipeInteraction;
use App\Review\UI\Http\Request\CollectionCreateRequest;
use App\Review\UI\Http\Request\RatingRequest;
use App\Review\UI\Http\Request\ReportCreateRequest;
use App\Review\UI\Http\Request\ReportResolveRequest;
use App\Review\UI\Http\Request\ReviewCreateRequest;
use App\Review\UI\Http\Request\ReviewModerationRequest;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\UI\Http\ApiErrorLocalizer;
use App\Shared\UI\Http\ApiErrorResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_USER')]
final class CommunityController
{
    public function __construct(
        private readonly CommunityService $community,
        private readonly RecipeRatingService $ratings,
        private readonly ApiErrorLocalizer $apiErrors,
        private readonly ModerationService $moderation,
        #[Target('community_mutation')]
        private readonly RateLimiterFactoryInterface $communityLimiter,
        #[Autowire(service: 'monolog.logger.audit')]
        private readonly LoggerInterface $auditLogger,
    ) {}

    #[Route('/api/community/favorites/{recipeId}', name: 'community_favorite', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('community_favorite', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function favorite(string $recipeId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        $this->assertUuid($recipeId, 'Recipe id');
        $this->consumeLimit($request, $user);
        try {
            $favorite = $this->community->toggleFavorite($user->getUserId(), $recipeId);
        } catch (UnavailableRecipeInteraction $exception) {
            throw new NotFoundHttpException('Recipe is not available.', $exception);
        }
        $this->auditLogger->notice('community.favorite.toggled', ['user_id' => $user->getUserId(), 'recipe_id' => $recipeId, 'favorite' => $favorite]);

        return new JsonResponse(['favorite' => $favorite]);
    }

    #[Route('/api/community/collections', name: 'community_collection', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('community_collection', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function collection(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        CollectionCreateRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        $this->consumeLimit($request, $user);
        $id = $this->community->createCollection($user->getUserId(), $payload->name);
        $this->auditLogger->notice('community.collection.created', ['user_id' => $user->getUserId(), 'collection_id' => $id]);

        return new JsonResponse(['id' => $id], 201);
    }

    #[Route('/api/community/ratings/{recipeId}', name: 'community_rating', methods: ['PUT'], format: 'json')]
    #[IsCsrfTokenValid('community_rating', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function rating(
        string $recipeId,
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        RatingRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        $this->assertUuid($recipeId, 'Recipe id');
        $this->consumeLimit($request, $user);
        $rating = $payload->rating ?? 0;
        try {
            $this->ratings->save($user->getUserId(), $recipeId, $rating);
        } catch (UnavailableRecipeInteraction $exception) {
            throw new NotFoundHttpException('Recipe is not available.', $exception);
        }
        $this->auditLogger->notice('community.rating.saved', ['user_id' => $user->getUserId(), 'recipe_id' => $recipeId, 'rating' => $rating]);

        return new JsonResponse(['rating' => $rating]);
    }

    #[Route('/api/community/reviews/{recipeId}', name: 'community_review', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('community_review', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function review(
        string $recipeId,
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ReviewCreateRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        $this->assertUuid($recipeId, 'Recipe id');
        $this->consumeLimit($request, $user);
        try {
            $id = $this->community->addReview(
                $user->getUserId(),
                $recipeId,
                $payload->rating,
                $payload->body,
            );
        } catch (OpinionsClosed) {
            return $this->apiErrors->localize(ApiErrorResponse::create(409, 'opinions_closed', $this->apiErrors->translate($request, 'community.opinions_closed')), $request);
        } catch (UnavailableRecipeInteraction $exception) {
            throw new NotFoundHttpException('Recipe is not available.', $exception);
        }
        $this->auditLogger->notice('community.review.created', ['user_id' => $user->getUserId(), 'recipe_id' => $recipeId, 'review_id' => $id]);

        // Keep the documented v1 legacy field for existing clients. Creation publishes immediately.
        return new JsonResponse(['id' => $id, 'status' => 'pending', 'publication_status' => 'published'], 201);
    }

    #[Route('/api/community/reports', name: 'community_report_create', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('community_report', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function createReport(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ReportCreateRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        $this->consumeLimit($request, $user);
        $this->assertUuid($payload->targetId, 'Report target id');

        $result = $this->moderation->createReport(
            $user->getUserId(),
            $payload->targetType,
            $payload->targetId,
            $payload->reason,
        );
        $this->auditLogger->notice('community.report.created', [
            'user_id' => $user->getUserId(),
            'target_type' => $payload->targetType,
            'target_id' => $payload->targetId,
            'reason' => $payload->reason,
            'duplicate' => !$result['created'],
        ]);

        return new JsonResponse(
            ['id' => $result['id'], 'duplicate' => !$result['created'], 'status' => 'reported'],
            $result['created'] ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    #[Route('/api/admin/reviews/{reviewId}', name: 'community_review_moderate', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('community_review_moderate', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    #[IsGranted('ROLE_ADMIN')]
    public function moderate(
        string $reviewId,
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ReviewModerationRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        $this->assertUuid($reviewId, 'Review id');
        $this->consumeLimit($request, $user);
        $this->moderation->moderateReview($reviewId, $payload->status);

        $this->auditLogger->notice('community.review.moderated', ['admin_id' => $user->getUserId(), 'review_id' => $reviewId, 'status' => $payload->status]);

        return new JsonResponse(['status' => $payload->status]);
    }

    #[Route('/api/admin/reports/{reportId}', name: 'community_report_resolve', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('community_report_resolve', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    #[IsGranted('ROLE_ADMIN')]
    public function resolveReport(
        string $reportId,
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ReportResolveRequest $payload,
        #[CurrentUser]
        IdentifiableUserInterface $user,
    ): JsonResponse {
        $this->assertUuid($reportId, 'Report id');
        $this->consumeLimit($request, $user);
        $this->moderation->resolveReport($user->getUserId(), $reportId, $payload->status);

        $this->auditLogger->notice('community.report.resolved', [
            'admin_id' => $user->getUserId(),
            'report_id' => $reportId,
            'status' => $payload->status,
        ]);

        return new JsonResponse(['status' => $payload->status]);
    }

    private function assertUuid(string $value, string $label): void
    {
        if (!Uuid::isValid($value)) {
            throw new UnprocessableEntityHttpException(sprintf('%s must be a valid UUID.', $label));
        }
    }

    private function consumeLimit(Request $request, IdentifiableUserInterface $user): void
    {
        $key = $user->getUserId() . '|' . ($request->getClientIp() ?? 'unknown');
        $limit = $this->communityLimiter->create($key)->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(
                max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                'Too many requests. Try again later.',
            );
        }
    }
}
