<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Repository\RecipeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
    ) {}

    #[Route('/', name: 'home', methods: ['GET'])]
    public function __invoke(): Response
    {
        $recipes = array_map(
            static fn(Recipe $recipe): array => [
                'slug' => $recipe->slug()->value(),
                'version' => $recipe->publishedVersion(),
            ],
            $this->recipes->findPublished(),
        );

        return $this->render('home/index.html.twig', [
            'recipes' => $recipes,
        ]);
    }
}
