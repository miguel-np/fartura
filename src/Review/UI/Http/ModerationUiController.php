<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\CommunityService;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class ModerationUiController extends AbstractController
{
    public function __construct(
        private readonly CommunityService $community,
    ) {}

    #[Route('/admin/opiniones', name: 'admin_review_queue', methods: ['GET'])]
    public function queue(): Response
    {
        return $this->render('admin/review_queue.html.twig', [
            'reviews' => $this->community->pendingReviews(),
        ]);
    }

    #[Route('/admin/opiniones/{reviewId}/moderar', name: 'admin_review_moderate', methods: ['POST'])]
    public function moderate(string $reviewId, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('moderate_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $status = (string) $request->request->get('status');

        try {
            $this->community->moderateReview($reviewId, $status);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'Estado de moderación no válido.');

            return $this->redirectToRoute('admin_review_queue', [], 303);
        }

        $this->addFlash('success', 'approved' === $status ? 'Opinión aprobada.' : 'Opinión rechazada.');

        return $this->redirectToRoute('admin_review_queue', [], 303);
    }
}
