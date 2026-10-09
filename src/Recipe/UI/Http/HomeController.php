<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Application\ReadModel\HomeDiscovery;
use App\Shared\Application\PersonalSpaceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly HomeDiscoveryQuery $discovery,
        private readonly PersonalSpaceService $personalSpace,
    ) {}

    #[Route(path: ['es' => '/es', 'gl' => '/gl'], name: 'home', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $home = $this->discovery->find($request->getLocale());

        return $this->render('home/index.html.twig', [
            'latest' => $home->latest,
            'top_rated' => $home->topRated,
            'different' => $home->different,
            'favorite_ids' => $this->favoriteIds($home),
        ]);
    }
    /** @return list<string> */
    private function favoriteIds(HomeDiscovery $home): array
    {
        $user = $this->getUser();
        if (!$user instanceof UserInterface) {
            return [];
        }

        $recipeIds = [];
        foreach ([...$home->latest, ...$home->topRated, ...$home->different] as $card) {
            $recipeIds[] = $card->id;
        }

        return $this->personalSpace->favoriteRecipeIds(
            $user->getUserIdentifier(),
            array_values(array_unique($recipeIds)),
        );
    }

}
