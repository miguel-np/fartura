<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\ModerationService;
use App\Review\Application\Query\ModerationReadRepository;
use App\Shared\Security\IdentifiableUserInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class ModerationUiController extends AbstractController
{
    public function __construct(
        private readonly ModerationService $moderation,
        private readonly ModerationReadRepository $moderationReads,
    ) {}

    #[Route(path: ['es' => '/es/admin/opiniones', 'gl' => '/gl/admin/opinions'], name: 'admin_review_queue', methods: ['GET'])]
    public function queue(Request $request): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $rating = (int) $request->query->get('rating', 0);
        $reviews = $this->moderationReads->pendingReviews($query, $rating >= 1 && $rating <= 5 ? $rating : null);

        return $this->render('admin/review_queue.html.twig', [
            'reviews' => $reviews,
            'total_reviews' => $this->moderationReads->moderationOverview()['pending_reviews_count'],
            'query' => $query,
            'rating' => $rating,
        ]);
    }

    #[Route(path: ['es' => '/es/admin/opiniones/{reviewId}/moderar', 'gl' => '/gl/admin/opinions/{reviewId}/moderar'], name: 'admin_review_moderate', methods: ['POST'])]
    public function moderate(string $reviewId, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('moderate_' . $reviewId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $status = (string) $request->request->get('status');

        try {
            $updated = $this->moderation->moderatePendingReview($reviewId, $status);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'admin.moderation_status_invalid');

            return $this->redirectToRoute('admin_review_queue', $this->queueFilters($request, 'rating'), 303);
        }

        if (!$updated) {
            $this->addFlash('error', 'admin.review_no_longer_pending');

            return $this->redirectToRoute('admin_review_queue', $this->queueFilters($request, 'rating'), 303);
        }

        $this->addFlash('success', 'approved' === $status ? 'admin.review_approved' : 'admin.review_rejected');

        return $this->redirectToRoute('admin_review_queue', $this->queueFilters($request, 'rating'), 303);
    }

    #[Route(path: ['es' => '/es/admin/denuncias', 'gl' => '/gl/admin/denuncias'], name: 'admin_report_queue', methods: ['GET'])]
    public function reportQueue(Request $request): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $status = (string) $request->query->get('status', '');
        $allowedStatuses = ['reported', 'reviewing', 'resolved', 'rejected'];

        if (!in_array($status, $allowedStatuses, true)) {
            $status = '';
        }

        $reports = $this->moderationReads->reports($query, '' === $status ? null : $status);

        return $this->render('admin/report_queue.html.twig', [
            'reports' => $reports,
            'total_reports' => $this->moderationReads->totalReports(),
            'query' => $query,
            'status' => $status,
        ]);
    }

    #[Route(path: ['es' => '/es/admin/denuncias/{reportId}/resolver', 'gl' => '/gl/admin/denuncias/{reportId}/resolver'], name: 'admin_report_resolve', methods: ['POST'])]
    public function resolveReport(string $reportId, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('moderate_report_' . $reportId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $status = (string) $request->request->get('status');

        try {
            $this->moderation->resolveReport($user->getUserId(), $reportId, $status);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'admin.report_update_failed');

            return $this->redirectToRoute('admin_report_queue', $this->queueFilters($request, 'status'), 303);
        }

        $this->addFlash('success', 'admin.report_updated');

        return $this->redirectToRoute('admin_report_queue', $this->queueFilters($request, 'status'), 303);
    }

    /** @return array<string, string> */
    private function queueFilters(Request $request, string $filter): array
    {
        return array_filter([
            'q' => $request->query->getString('q'),
            $filter => $request->query->getString($filter),
        ], static fn(string $value): bool => '' !== $value);
    }
}
