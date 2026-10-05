<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly HomeDiscoveryQuery $discovery,
    ) {}

    #[Route(path: ['es' => '/es', 'gl' => '/gl'], name: 'home', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $home = $this->discovery->find($request->getLocale());

        return $this->render('home/index.html.twig', [
            'latest' => $home->latest,
            'top_rated' => $home->topRated,
            'different' => $home->different,
        ]);
    }
}
