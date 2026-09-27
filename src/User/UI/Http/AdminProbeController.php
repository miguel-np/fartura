<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminProbeController
{
    #[Route('/admin', name: 'admin_probe', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}
