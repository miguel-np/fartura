<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeLocalizationRepository $localizations,
    ) {}

    #[Route(path: ['es' => '/es', 'gl' => '/gl'], name: 'home', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $items = [];
        foreach ($this->localizations->findLatestPublishedForInterfaceLocale($request->getLocale()) as $localization) {
            $recipe = $this->recipes->get($localization->recipeId());
            $version = $recipe?->publishedVersion();
            if (null === $version || $version->versionNumber() !== $localization->versionNumber()) {
                continue;
            }

            $items[] = [
                'slug' => $localization->slug()->value(),
                'title' => $localization->title(),
                'description' => $localization->description(),
                'content_locale' => $localization->locale(),
                'version' => $version,
            ];
        }

        return $this->render('home/index.html.twig', [
            'recipes' => $items,
        ]);
    }
}
