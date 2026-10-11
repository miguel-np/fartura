<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Domain\Model\RecipeSitemapEntry;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SeoController
{
    private const MAX_SITEMAP_URLS_PER_FILE = 50000;
    private const MAX_SITEMAP_FILES_PER_LOCALE = 50000;
    private const MAX_SITEMAP_INDEX_FILES = 50000;
    private const FIRST_PAGE_RECIPE_LIMIT = self::MAX_SITEMAP_URLS_PER_FILE - 1;
    private const LOCALES = ['es', 'gl'];

    public function __construct(
        private readonly RecipeLocalizationRepository $localizations,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    #[Route('/robots.txt', name: 'seo_robots', methods: ['GET'])]
    public function robots(Request $request): Response
    {
        $body = "User-agent: *\nAllow: /\nDisallow: /es/admin\nDisallow: /gl/admin\nDisallow: /es/acceder\nDisallow: /gl/entrar\nDisallow: /es/registro\nDisallow: /gl/rexistro\nDisallow: /es/editor\nDisallow: /gl/editor\nDisallow: /es/favoritos\nDisallow: /gl/favoritos\nDisallow: /es/colecciones\nDisallow: /gl/coleccions\nDisallow: /es/buscar\nDisallow: /gl/procurar\n";
        $body .= 'Sitemap: ' . $request->getSchemeAndHttpHost() . "/sitemap.xml\n";

        return new Response(
            $body,
            200,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    #[Route('/sitemap.xml', name: 'seo_sitemap', methods: ['GET'])]
    public function sitemapIndex(Request $request): Response
    {
        $partCounts = [];
        $totalSitemapFiles = 0;
        foreach (self::LOCALES as $locale) {
            $partCounts[$locale] = $this->partCount($locale);
            $totalSitemapFiles += $partCounts[$locale];
        }
        if ($totalSitemapFiles > self::MAX_SITEMAP_INDEX_FILES) {
            throw new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(
                null,
                'Sitemap index capacity exceeded; hierarchical sitemap indexing is required.',
            );
        }

        $base = $request->getSchemeAndHttpHost();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach (self::LOCALES as $locale) {
            for ($page = 1; $page <= $partCounts[$locale]; ++$page) {
                $xml .= '<sitemap><loc>' . $this->escape($base . '/sitemap-' . $locale . '-' . $page . '.xml') . '</loc></sitemap>';
            }
        }
        $xml .= '</sitemapindex>';

        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    #[Route('/sitemap-{locale}-{page}.xml', name: 'seo_sitemap_part', requirements: ['locale' => 'es|gl', 'page' => '\\d+'], methods: ['GET'])]
    public function sitemapPart(string $locale, int $page): Response
    {
        // A sitemap index may reference at most 50,000 sitemap files.
        // Avoid a full database count on every segment request.
        if ($page < 1 || $page > self::MAX_SITEMAP_FILES_PER_LOCALE) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }

        $offset = 1 === $page ? 0 : self::FIRST_PAGE_RECIPE_LIMIT + (($page - 2) * self::MAX_SITEMAP_URLS_PER_FILE);
        $limit = 1 === $page ? self::FIRST_PAGE_RECIPE_LIMIT : self::MAX_SITEMAP_URLS_PER_FILE;
        $entries = $this->localizations->findPublishedSitemapPage($locale, $limit, $offset);
        if (1 !== $page && [] === $entries) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        if (1 === $page) {
            $home = $this->urls->generate('home', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL);
            $xml .= '<url><loc>' . $this->escape($home) . '</loc></url>';
        }

        foreach ($entries as $entry) {
            $xml .= $this->sitemapUrl($entry);
        }
        $xml .= '</urlset>';

        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function sitemapUrl(RecipeSitemapEntry $entry): string
    {
        $url = $this->urls->generate('recipe_public', ['_locale' => $entry->locale, 'slug' => $entry->slug], UrlGeneratorInterface::ABSOLUTE_URL);
        $xml = '<url><loc>' . $this->escape($url) . '</loc>';
        if (null !== $entry->modifiedAt) {
            $xml .= '<lastmod>' . $entry->modifiedAt->format('Y-m-d') . '</lastmod>';
        }

        return $xml . '</url>';
    }

    private function partCount(string $locale): int
    {
        $recipeCount = $this->localizations->countPublished($locale);
        if ($recipeCount <= self::FIRST_PAGE_RECIPE_LIMIT) {
            return 1;
        }

        return 1 + (int) ceil(($recipeCount - self::FIRST_PAGE_RECIPE_LIMIT) / self::MAX_SITEMAP_URLS_PER_FILE);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
