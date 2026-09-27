<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Repository\RecipeRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PublicRecipeController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
    ) {}

    #[Route('/receitas/{slug}', name: 'recipe_public', methods: ['GET'])]
    public function __invoke(string $slug): Response
    {
        $recipe = $this->recipes->findPublishedBySlug($slug);

        if (null === $recipe || null === $recipe->publishedVersion()) {
            throw new NotFoundHttpException();
        }

        $version = $recipe->publishedVersion();
        $canonical = '/receitas/' . $recipe->slug()->value();

        return new Response(
            $this->renderHtml($version->title(), $version->description(), $canonical),
            200,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        );
    }

    private function renderHtml(string $title, ?string $description, string $canonical): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeDescription = htmlspecialchars($description ?? 'Receta de Fartura.', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCanonical = htmlspecialchars($canonical, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $jsonLd = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            'name' => $title,
            'description' => $description,
            'url' => $canonical,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return '<!doctype html><html lang="es"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $safeTitle . ' | Fartura</title>'
            . '<meta name="description" content="' . $safeDescription . '">'
            . '<link rel="canonical" href="' . $safeCanonical . '">'
            . '<script type="application/ld+json">' . $jsonLd . '</script>'
            . '</head><body><main><article><h1>' . $safeTitle . '</h1>'
            . '<p>' . $safeDescription . '</p></article></main></body></html>';
    }
}
