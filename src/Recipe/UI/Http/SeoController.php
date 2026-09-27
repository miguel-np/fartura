<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Repository\RecipeRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SeoController
{
    private const MAX_SITEMAP_URLS = 50000;

    public function __construct(
        private readonly RecipeRepository $recipes,
    ) {}

    #[Route('/robots.txt', name: 'seo_robots', methods: ['GET'])]
    public function robots(): Response
    {
        return new Response(
            "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /login\nDisallow: /registro\nDisallow: /editor\nDisallow: /favoritos\nDisallow: /colecciones\nDisallow: /buscar\nSitemap: /sitemap.xml\n",
            200,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    #[Route('/sitemap.xml', name: 'seo_sitemap', methods: ['GET'])]
    public function sitemap(Request $request): Response
    {
        $base = $request->getSchemeAndHttpHost();
        $urls = [$base . '/'];

        foreach ($this->recipes->findPublishedSlugs(self::MAX_SITEMAP_URLS) as $slug) {
            $urls[] = $base . '/receitas/' . $slug;
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($urls as $url) {
            $xml .= '<url><loc>' . htmlspecialchars($url, ENT_XML1) . '</loc></url>';
        }
        $xml .= '</urlset>';

        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
