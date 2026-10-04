<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LogoutController
{
    #[Route(path: ['es' => '/es/salir', 'gl' => '/gl/sair'], name: 'app_logout', methods: ['GET'])]
    public function __invoke(): never
    {
        throw new \LogicException('The /logout route is intercepted by Symfony Security.');
    }
}
