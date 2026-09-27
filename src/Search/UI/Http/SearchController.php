<?php

declare(strict_types=1);

namespace App\Search\UI\Http;

use App\Search\Application\Port\SearchEngine;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class SearchController
{
    public function __construct(
        private readonly SearchEngine $search,
    ) {}

    #[Route('/buscar', name: 'search_recipes', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        return new JsonResponse([
            'query' => trim((string) $request->query->get('q', '')),
            'results' => $this->search->search((string) $request->query->get('q', '')),
        ]);
    }
}
