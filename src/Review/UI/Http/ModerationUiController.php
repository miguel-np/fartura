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

#[IsGranted('ROLE_ADMIN')]
final class ModerationUiController extends AbstractController
{
    public function __construct(
        private readonly CommunityService $community,
    ) {}

    #[Route(path: ['es' => '/es/admin/opiniones', 'gl' => '/gl/admin/opinions'], name: 'admin_review_queue', methods: ['GET'])]
    public function queue(Request $request): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $rating = (int) $request->query->get('rating', 0);
        $allReviews = $this->community->pendingReviews();

        $reviews = array_values(array_filter($allReviews, static function (array $review) use ($query, $rating): bool {
            if ($rating >= 1 && $rating <= 5 && (int) $review['rating'] !== $rating) {
                return false;
            }

            if ('' === $query) {
                return true;
            }

            $haystack = mb_strtolower(implode(' ', [
                (string) ($review['title'] ?? ''),
                (string) ($review['slug'] ?? ''),
                (string) ($review['author_email'] ?? ''),
                (string) ($review['body'] ?? ''),
            ]));

            return str_contains($haystack, mb_strtolower($query));
        }));

        return $this->render('admin/review_queue.html.twig', [
            'reviews' => $reviews,
            'total_reviews' => count($allReviews),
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
            $this->community->moderateReview($reviewId, $status);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'admin.moderation_status_invalid');

            return $this->redirectToRoute('admin_review_queue', [], 303);
        }

        $this->addFlash('success', 'approved' === $status ? 'admin.review_approved' : 'admin.review_rejected');

        return $this->redirectToRoute('admin_review_queue', [], 303);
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

        $allReports = $this->community->reports();

        $reports = array_values(array_filter($allReports, static function (array $report) use ($query, $status): bool {
            if ('' !== $status && $report['status'] !== $status) {
                return false;
            }

            if ('' === $query) {
                return true;
            }

            $haystack = mb_strtolower(implode(' ', [
                (string) $report['target_type'],
                (string) $report['target_id'],
                (string) $report['reason'],
                (string) $report['reporter_email'],
            ]));

            return str_contains($haystack, mb_strtolower($query));
        }));

        return $this->render('admin/report_queue.html.twig', [
            'reports' => $reports,
            'total_reports' => count($allReports),
            'query' => $query,
            'status' => $status,
        ]);
    }

    #[Route(path: ['es' => '/es/admin/denuncias/{reportId}/resolver', 'gl' => '/gl/admin/denuncias/{reportId}/resolver'], name: 'admin_report_resolve', methods: ['POST'])]
    public function resolveReport(string $reportId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if (!$this->isCsrfTokenValid('moderate_report_' . $reportId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $status = (string) $request->request->get('status');

        try {
            $this->community->resolveReport($user->getUserIdentifier(), $reportId, $status);
        } catch (InvalidArgumentException) {
            $this->addFlash('error', 'moderation.report.failed');

            return $this->redirectToRoute('admin_report_queue', [], 303);
        }

        return $this->redirectToRoute('admin_report_queue', [], 303);
    }
}
