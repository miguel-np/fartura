<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class CommunityController
{
    public function __construct(
        private readonly CommunityService $community,
    ) {}

    #[Route('/api/community/favorites/{recipeId}', name: 'community_favorite', methods: ['POST'])]
    public function favorite(string $recipeId, #[CurrentUser] UserInterface $user): JsonResponse
    {
        return new JsonResponse([
            'favorite' => $this->community->toggleFavorite($user->getUserIdentifier(), $recipeId),
        ]);
    }

    #[Route('/api/community/collections', name: 'community_collection', methods: ['POST'])]
    public function collection(Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $payload = $request->toArray();
        $name = trim((string) ($payload['name'] ?? ''));

        if ('' === $name || mb_strlen($name) > 120) {
            return new JsonResponse(['error' => 'Collection name is required.'], 422);
        }

        return new JsonResponse([
            'id' => $this->community->createCollection($user->getUserIdentifier(), $name),
        ], 201);
    }

    #[Route('/api/community/reviews/{recipeId}', name: 'community_review', methods: ['POST'])]
    public function review(string $recipeId, Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $payload = $request->toArray();

        return new JsonResponse([
            'id' => $this->community->addReview(
                $user->getUserIdentifier(),
                $recipeId,
                (int) ($payload['rating'] ?? 0),
                isset($payload['body']) ? (string) $payload['body'] : null,
            ),
            'status' => 'pending',
        ], 201);
    }

    #[Route('/api/admin/reviews/{reviewId}', name: 'community_review_moderate', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function moderate(string $reviewId, Request $request): JsonResponse
    {
        $status = (string) ($request->toArray()['status'] ?? '');
        $this->community->moderateReview($reviewId, $status);

        return new JsonResponse(['status' => $status]);
    }
}
