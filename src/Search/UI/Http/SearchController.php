<?php

declare(strict_types=1);

namespace App\Search\UI\Http;

use App\Discovery\Application\Query\ExploreRecipesQuery;
use App\Discovery\Application\ReadModel\ExploreRecipeCard;
use App\Search\Application\Port\SearchEngine;
use App\Shared\Application\PersonalSpaceService;
use App\Shared\Security\IdentifiableUserInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SearchController extends AbstractController
{
    public function __construct(
        private readonly SearchEngine $search,
        private readonly ExploreRecipesQuery $explore,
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
                'results' => $this->publicResults($results),
            ]);
        }

        $exploreCards = '' === $query ? $this->explore->explore($request->getLocale()) : [];
        $recipeIds = '' === $query
            ? array_map(static fn(ExploreRecipeCard $card): string => $card->id, $exploreCards)
            : array_column($results, 'recipe_id');

        return $this->render('search/results.html.twig', [
            'query' => $query,
            'results' => $results,
            'explore_recipes' => $exploreCards,
            'favorite_ids' => $this->favoriteIds($recipeIds),
        ]);
    }
    #[Route(path: ['es' => '/es/buscar/autocomplete', 'gl' => '/gl/procurar/autocomplete'], name: 'search_autocomplete', methods: ['GET'])]
    public function autocomplete(Request $request): JsonResponse
    {
        $query = trim((string) $request->query->get('q', ''));

        return new JsonResponse([
            'query' => $query,
            'results' => $this->publicResults($this->search->search($query, $request->getLocale(), 6)),
        ]);
    }
    /**
     * @param list<array<string, mixed>> $results
     *
     * @return list<array<string, mixed>>
     */
    private function publicResults(array $results): array
    {
        $fields = array_flip(['recipe_id', 'slug', 'title', 'description', 'locale']);

        return array_map(static fn(array $result): array => array_intersect_key($result, $fields), $results);
    }

    /**
     * @param list<string> $recipeIds
     *
     * @return list<string>
     */
    private function favoriteIds(array $recipeIds): array
    {
        $user = $this->getUser();
        if (!$user instanceof IdentifiableUserInterface || [] === $recipeIds) {
            return [];
        }

        return $this->personalSpace->favoriteRecipeIds(
            $user->getUserId(),
            array_values(array_unique($recipeIds)),
        );
    }

}
