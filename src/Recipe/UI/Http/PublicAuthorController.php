<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\PublicAuthorRecipesQuery;
use App\Shared\Security\PublicUserProfileReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

final class PublicAuthorController extends AbstractController
{
    private const int PAGE_SIZE = 12;

    public function __construct(
        private readonly PublicUserProfileReader $publicUserProfiles,
        private readonly PublicAuthorRecipesQuery $recipes,
    ) {}

    #[Route(
        path: ['es' => '/es/autores/{authorId}', 'gl' => '/gl/autores/{authorId}'],
        name: 'public_author_profile',
        requirements: ['authorId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET'],
    )]
    public function __invoke(string $authorId, Request $request): Response
    {
        if (!Uuid::isValid($authorId)) {
            throw new NotFoundHttpException();
        }
        $authorId = strtolower($authorId);

        if (!$this->publicUserProfiles->publicProfileAvailableFor($authorId)) {
            throw new NotFoundHttpException();
        }

        $authorName = $this->publicUserProfiles->publicDisplayNameFor($authorId);
        if (null === $authorName || '' === trim($authorName)) {
            throw new NotFoundHttpException();
        }

        $totalRecipes = $this->recipes->countVisiblePublished($authorId);
        $pageCount = max(1, (int) ceil($totalRecipes / self::PAGE_SIZE));
        $page = max(1, $request->query->getInt('page', 1));
        if ($page > $pageCount) {
            throw new NotFoundHttpException();
        }

        $recipes = $totalRecipes > 0
            ? $this->recipes->findVisiblePublished($authorId, $request->getLocale(), self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE)
            : [];

        $urlForLocale = function (string $locale) use ($authorId, $page): string {
            $parameters = ['_locale' => $locale, 'authorId' => $authorId];
            if ($page > 1) {
                $parameters['page'] = $page;
            }

            return $this->generateUrl('public_author_profile', $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        };

        $canonical = $urlForLocale($request->getLocale());
        $alternates = [
            'es' => $urlForLocale('es'),
            'gl' => $urlForLocale('gl'),
        ];

        $paginationUrl = function (int $targetPage) use ($authorId, $request): string {
            $parameters = ['_locale' => $request->getLocale(), 'authorId' => $authorId];
            if ($targetPage > 1) {
                $parameters['page'] = $targetPage;
            }

            return $this->generateUrl('public_author_profile', $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        };

        return $this->render('author/show.html.twig', [
            'author_name' => $authorName,
            'recipes' => $recipes,
            'total_recipes' => $totalRecipes,
            'current_page' => $page,
            'page_count' => $pageCount,
            'canonical' => $canonical,
            'alternates' => $alternates,
            'previous_url' => $page > 1 ? $paginationUrl($page - 1) : null,
            'next_url' => $page < $pageCount ? $paginationUrl($page + 1) : null,
        ]);
    }
}
