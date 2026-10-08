<?php

declare(strict_types=1);

namespace App\Media\UI\Http;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\PublicContentVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PublicRecipeCoverController extends AbstractController
{
    private const array ALLOWED_VARIANTS = ['thumb', 'medium', 'large'];

    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly MediaAssetRepository $assets,
        private readonly ObjectStorage $storage,
        private readonly PublicContentVisibility $visibility,
    ) {}

    #[Route('/media/recipes/{recipeId}/cover/{variant}.webp', name: 'recipe_cover_media', methods: ['GET'], requirements: ['variant' => 'thumb|medium|large'])]
    public function __invoke(string $recipeId, string $variant, Request $request): Response
    {
        if (!in_array($variant, self::ALLOWED_VARIANTS, true)) {
            throw new NotFoundHttpException();
        }

        try {
            $recipe = $this->recipes->get(RecipeId::fromString($recipeId));
        } catch (\Throwable) {
            throw new NotFoundHttpException();
        }

        $coverMediaId = $recipe?->coverMediaId();
        if (null === $recipe || null === $coverMediaId || null === $recipe->publishedVersion()) {
            throw new NotFoundHttpException();
        }

        if (!$this->visibility->isVisible('recipe', $recipeId)) {
            throw new NotFoundHttpException();
        }

        $asset = $this->assets->get($coverMediaId);
        if (null === $asset || 'ready' !== $asset->status()->value) {
            throw new NotFoundHttpException();
        }

        $variantData = $asset->variants()[$variant] ?? null;
        if (!is_array($variantData) || !isset($variantData['path'], $variantData['mimeType'])) {
            throw new NotFoundHttpException();
        }

        $etag = '"' . hash('sha256', $asset->id() . ':' . $asset->updatedAt()->format(DATE_ATOM) . ':' . $variant) . '"';
        if ($request->headers->get('If-None-Match') === $etag) {
            return new Response(null, Response::HTTP_NOT_MODIFIED, ['ETag' => $etag, 'Cache-Control' => 'public, max-age=31536000, immutable']);
        }

        try {
            $contents = $this->storage->get((string) $variantData['path']);
        } catch (\Throwable) {
            throw new NotFoundHttpException();
        }

        return new Response($contents, Response::HTTP_OK, [
            'Content-Type' => (string) $variantData['mimeType'],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
