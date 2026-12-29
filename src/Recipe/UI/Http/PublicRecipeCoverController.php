<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Recipe\Application\Query\PublicRecipeCoverQuery;
use App\Recipe\Domain\Model\RecipeId;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PublicRecipeCoverController extends AbstractController
{
    private const array ALLOWED_VARIANTS = ['thumb', 'medium', 'large'];
    private const string CACHE_CONTROL = 'public, no-cache, max-age=0, must-revalidate';

    public function __construct(
        private readonly PublicRecipeCoverQuery $covers,
        private readonly MediaAssetRepository $assets,
        private readonly ObjectStorage $storage,
    ) {}

    #[Route('/media/recipes/{recipeId}/cover/{variant}.webp', name: 'recipe_cover_media', methods: ['GET'], requirements: ['variant' => 'thumb|medium|large'])]
    public function __invoke(string $recipeId, string $variant, Request $request): Response
    {
        if (!in_array($variant, self::ALLOWED_VARIANTS, true)) {
            throw new NotFoundHttpException();
        }

        try {
            $id = RecipeId::fromString($recipeId);
        } catch (InvalidArgumentException) {
            throw new NotFoundHttpException();
        }

        $coverMediaId = $this->covers->findMediaId($id);
        if (null === $coverMediaId) {
            throw new NotFoundHttpException();
        }

        $asset = $this->assets->get($coverMediaId);
        if (null === $asset || 'ready' !== $asset->status()->value) {
            throw new NotFoundHttpException();
        }

        $variantData = $asset->variants()[$variant] ?? null;
        if (!is_array($variantData)) {
            throw new NotFoundHttpException();
        }

        $variantPath = $variantData['path'];
        $variantMimeType = $variantData['mimeType'];

        $etag = hash('sha256', $asset->id() . ':' . $asset->updatedAt()->format(DATE_ATOM) . ':' . $variant);
        $response = new Response('', Response::HTTP_OK, [
            'Content-Type' => $variantMimeType,
            'Cache-Control' => self::CACHE_CONTROL,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setEtag($etag);
        if ($response->isNotModified($request)) {
            return $response;
        }

        try {
            $response->setContent($this->storage->get($variantPath));
        } catch (\Throwable) {
            throw new NotFoundHttpException();
        }

        return $response;
    }
}
