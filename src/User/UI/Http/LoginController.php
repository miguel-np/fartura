<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Security\LocalReturnPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class LoginController extends AbstractController
{
    #[Route(path: ['es' => '/es/acceder', 'gl' => '/gl/entrar'], name: 'app_login', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, AuthenticationUtils $authenticationUtils): Response
    {
        $target = LocalReturnPath::sanitize($request->query->get('return'));
        if (1 === preg_match('~^/(?:es/recetas|gl/receitas)/[^/?#]+(?:\?[^#]*)?(?:#community-reviews)?$~D', $target)) {
            $request->getSession()->set('_security.main.target_path', $target);
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }
}
