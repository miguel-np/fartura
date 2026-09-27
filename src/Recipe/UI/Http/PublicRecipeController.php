<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Repository\RecipeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PublicRecipeController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
    ) {}

    #[Route('/receitas/{slug}', name: 'recipe_public', methods: ['GET'])]
    public function __invoke(string $slug): Response
    {
        $recipe = $this->recipes->findPublishedBySlug($slug);
        $version = $recipe?->publishedVersion();

        if (null === $recipe || null === $version) {
            throw new NotFoundHttpException();
        }

        $canonical = '/receitas/' . $recipe->slug()->value();
        $jsonLd = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $version->title(),
            'description' => $version->description(),
            'url' => $canonical,
            'recipeYield' => null === $version->servings() ? null : (string) $version->servings(),
            'totalTime' => $this->isoDuration(($version->prepMinutes() ?? 0) + ($version->cookMinutes() ?? 0)),
            'recipeIngredient' => array_map(
                static fn($ingredient): string => trim(($ingredient->quantity() ?? '') . ' ' . $ingredient->unit() . ' ' . $ingredient->ingredientReference()),
                $version->ingredients(),
            ),
            'recipeInstructions' => array_map(
                static fn($step): array => [
                    '@type' => 'HowToStep',
                    'position' => $step->position(),
                    'text' => $step->instruction(),
                ],
                $version->steps(),
            ),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->render('recipe/show.html.twig', [
            'recipe' => $version,
            'recipe_id' => $recipe->id()->value(),
            'canonical' => $canonical,
            'json_ld' => $jsonLd,
        ]);
    }

    private function isoDuration(int $minutes): ?string
    {
        return $minutes > 0 ? 'PT' . $minutes . 'M' : null;
    }
}
