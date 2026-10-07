<?php

declare(strict_types=1);

namespace App\Search\UI\Http;

use App\Search\Application\Port\SearchEngine;
use App\Shared\Application\PersonalSpaceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

final class SearchController extends AbstractController
{
    public function __construct(
        private readonly SearchEngine $search,
        private readonly PersonalSpaceService $personalSpace,
    ) {}

    #[Route(path: ['es' => '/es/buscar', 'gl' => '/gl/procurar'], name: 'search_recipes', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $results = $this->search->search($query, $request->getLocale());

        if (str_contains($request->headers->get('Accept', ''), 'application/json')) {
            return new JsonResponse([
                'query' => $query,
                'results' => $results,
            ]);
        }

        return $this->render('search/results.html.twig', [
            'query' => $query,
            'results' => $results,
            'favorite_ids' => $this->favoriteIds($results),
        ]);
    }

    /**
     * @param list<array{recipe_id: string, slug: string, title: string, description: ?string, locale: string}> $results
     *
     * @return list<string>
     */
    private function favoriteIds(array $results): array
    {
        $user = $this->getUser();
        if (!$user instanceof UserInterface || [] === $results) {
            return [];
        }

        return $this->personalSpace->favoriteRecipeIds(
            $user->getUserIdentifier(),
            array_values(array_unique(array_map(
                static fn(array $result): string => $result['recipe_id'],
                $results,
            ))),
        );
    }

    #[Route(path: ['es' => '/es/buscar/autocomplete', 'gl' => '/gl/procurar/autocomplete'], name: 'search_autocomplete', methods: ['GET'])]
    public function autocomplete(Request $request): JsonResponse
    {
        $query = trim((string) $request->query->get('q', ''));

        return new JsonResponse([
            'query' => $query,
            'results' => $this->search->search($query, $request->getLocale(), 6),
        ]);
    }
}
