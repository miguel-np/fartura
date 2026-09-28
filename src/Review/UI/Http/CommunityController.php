<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class CommunityController
{
    public function __construct(
        private readonly CommunityService $community,
        #[Target('community_mutation')]
        private readonly RateLimiterFactoryInterface $communityLimiter,
        #[Autowire(service: 'monolog.logger.audit')]
        private readonly LoggerInterface $auditLogger,
    ) {}

    #[Route('/api/community/favorites/{recipeId}', name: 'community_favorite', methods: ['POST'])]
    #[IsCsrfTokenValid('community_favorite', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function favorite(string $recipeId, Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $this->consumeLimit($request, $user);
        $favorite = $this->community->toggleFavorite($user->getUserIdentifier(), $recipeId);
        $this->auditLogger->notice('community.favorite.toggled', ['user_id' => $user->getUserIdentifier(), 'recipe_id' => $recipeId, 'favorite' => $favorite]);

        return new JsonResponse(['favorite' => $favorite]);
    }

    #[Route('/api/community/collections', name: 'community_collection', methods: ['POST'])]
    #[IsCsrfTokenValid('community_collection', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function collection(Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $this->consumeLimit($request, $user);
        $payload = $request->toArray();
        $name = trim((string) ($payload['name'] ?? ''));

        if ('' === $name || mb_strlen($name) > 120) {
            return new JsonResponse(['error' => 'Collection name is required.'], 422);
        }

        $id = $this->community->createCollection($user->getUserIdentifier(), $name);
        $this->auditLogger->notice('community.collection.created', ['user_id' => $user->getUserIdentifier(), 'collection_id' => $id]);

        return new JsonResponse(['id' => $id], 201);
    }

    #[Route('/api/community/reviews/{recipeId}', name: 'community_review', methods: ['POST'])]
    #[IsCsrfTokenValid('community_review', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function review(string $recipeId, Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $this->consumeLimit($request, $user);
        $payload = $request->toArray();

        $id = $this->community->addReview(
            $user->getUserIdentifier(),
            $recipeId,
            (int) ($payload['rating'] ?? 0),
            isset($payload['body']) ? (string) $payload['body'] : null,
        );
        $this->auditLogger->notice('community.review.created', ['user_id' => $user->getUserIdentifier(), 'recipe_id' => $recipeId, 'review_id' => $id]);

        return new JsonResponse(['id' => $id, 'status' => 'pending'], 201);
    }

    #[Route('/api/admin/reviews/{reviewId}', name: 'community_review_moderate', methods: ['POST'])]
    #[IsCsrfTokenValid('community_review_moderate', tokenKey: 'X-CSRF-TOKEN', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    #[IsGranted('ROLE_ADMIN')]
    public function moderate(string $reviewId, Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $this->consumeLimit($request, $user);
        $status = (string) ($request->toArray()['status'] ?? '');
        $this->community->moderateReview($reviewId, $status);

        $this->auditLogger->notice('community.review.moderated', ['admin_id' => $user->getUserIdentifier(), 'review_id' => $reviewId, 'status' => $status]);

        return new JsonResponse(['status' => $status]);
    }

    private function consumeLimit(Request $request, UserInterface $user): void
    {
        $key = $user->getUserIdentifier() . '|' . ($request->getClientIp() ?? 'unknown');
        $limit = $this->communityLimiter->create($key)->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(
                max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                'Too many community mutations. Try again later.',
            );
        }
    }
}
