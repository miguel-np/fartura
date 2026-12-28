<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Application\ModerationOverviewReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminDashboardController extends AbstractController
{
    public function __construct(
        private readonly ModerationOverviewReader $moderation,
    ) {}

    #[Route(path: ['es' => '/es/admin', 'gl' => '/gl/admin'], name: 'admin_dashboard', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('admin/dashboard.html.twig', $this->moderation->moderationOverview());
    }
}
