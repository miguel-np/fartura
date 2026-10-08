<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Review\Application\CommunityService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminDashboardController extends AbstractController
{
    public function __construct(
        private readonly CommunityService $community,
    ) {}

    #[Route(path: ['es' => '/es/admin', 'gl' => '/gl/admin'], name: 'admin_dashboard', methods: ['GET'])]
    public function __invoke(): Response
    {
        $pendingReviews = $this->community->pendingReviews();
        $reports = $this->community->reports();

        $openReports = array_values(array_filter(
            $reports,
            static fn (array $report): bool => in_array($report['status'], ['reported', 'reviewing'], true),
        ));

        return $this->render('admin/dashboard.html.twig', [
            'pending_reviews_count' => count($pendingReviews),
            'open_reports_count' => count($openReports),
        ]);
    }
}
