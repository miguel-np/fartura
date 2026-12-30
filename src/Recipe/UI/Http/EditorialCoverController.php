<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Media\Application\ImageInputPolicy;
use App\Media\Application\ImageUploadService;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Media\Domain\Model\MediaAsset;
use App\Recipe\Application\RecipeCoverSelection;
use App\Recipe\Application\RecipeCoverSelectionRepository;
use App\Recipe\Domain\Model\RecipeId;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted(RecipePublisherPolicy::ATTRIBUTE)]
final class EditorialCoverController extends AbstractController
{
    public function __construct(
        private readonly RecipeCoverSelectionRepository $selections,
        private readonly ImageUploadService $uploads,
        private readonly MediaAssetRepository $assets,
        private readonly ObjectStorage $storage,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route(path: ['es' => '/es/editor/recetas/{id}/portada', 'gl' => '/gl/editor/receitas/{id}/portada'], name: 'editorial_recipe_cover', methods: ['GET', 'POST'])]
    public function __invoke(string $id, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        $recipeId = $this->recipeId($id);
        $author = $user->getUserId();
        $selection = $this->selection($recipeId, $author);
        if (!$request->isMethod('POST')) {
            return $this->renderPage($recipeId, $author, $selection);
        }
        // PHP drops multipart fields above post_max_size, including the CSRF token.
        // This read-only error is specific to the authorized author and changes no state.
        if ($request->server->getInt('CONTENT_LENGTH') > 10485760) {
            return $this->renderPage($recipeId, $author, $selection, 'editorial.cover_invalid', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (!$this->isCsrfTokenValid('editorial_cover_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $expected = $this->expectedSelection($request);
        if (null === $expected || $expected->currentId !== $selection->currentId || $expected->pendingId !== $selection->pendingId) {
            return $this->renderPage($recipeId, $author, $selection, 'editorial.cover_conflict', Response::HTTP_CONFLICT);
        }

        $action = $request->request->getString('cover_action');
        if ('upload' === $action) {
            return $this->upload($request, $recipeId, $author, $expected);
        }
        $changed = match ($action) {
            'apply' => null !== $expected->pendingId && $this->selections->apply($recipeId, $author, $expected->pendingId, $expected),
            'cancel' => $this->selections->clearPending($recipeId, $author, $expected),
            'remove' => $this->selections->removeCover($recipeId, $author, $expected),
            default => false,
        };
        if (!$changed) {
            return $this->renderPage($recipeId, $author, $this->selection($recipeId, $author), 'editorial.cover_conflict', Response::HTTP_CONFLICT);
        }
        $this->addFlash('success', match ($action) {
            'apply' => 'editorial.cover_applied',
            'cancel' => 'editorial.cover_cancelled',
            default => 'editorial.cover_removed',
        });

        return $this->redirectToRoute('editorial_recipe_cover', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/portada/estado', 'gl' => '/gl/editor/receitas/{id}/portada/estado'], name: 'editorial_recipe_cover_status', methods: ['GET'])]
    public function status(string $id, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        $author = $user->getUserId();
        $selection = $this->selection($this->recipeId($id), $author);
        $pending = $this->ownedAsset($selection->pendingId, $author);

        return new JsonResponse([
            'pendingId' => $selection->pendingId,
            'status' => $this->pendingStatus($selection, $pending),
        ], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route(path: ['es' => '/es/editor/recetas/{id}/portada/preview/{asset}', 'gl' => '/gl/editor/receitas/{id}/portada/preview/{asset}'], name: 'editorial_recipe_cover_preview', methods: ['GET'])]
    public function preview(string $id, string $asset, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        $author = $user->getUserId();
        $selection = $this->selection($this->recipeId($id), $author);
        if (!in_array($asset, [$selection->currentId, $selection->pendingId], true)) {
            throw new NotFoundHttpException();
        }
        $media = $this->ownedAsset($asset, $author);
        $variant = $media?->variants()['thumb'] ?? null;
        if ('ready' !== $media?->status()->value || null === $variant || 'image/webp' !== $variant['mimeType']) {
            throw new NotFoundHttpException();
        }
        try {
            $contents = $this->storage->get($variant['path']);
        } catch (\Throwable) {
            throw new NotFoundHttpException();
        }

        return new Response($contents, Response::HTTP_OK, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function upload(Request $request, RecipeId $recipeId, string $author, RecipeCoverSelection $expected): Response
    {
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > ImageInputPolicy::MAX_BYTES) {
            return $this->renderPage($recipeId, $author, $expected, 'editorial.cover_invalid', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $contents = file_get_contents($file->getPathname());
            if (false === $contents) {
                throw new InvalidArgumentException('Cannot read image.');
            }
            $asset = $this->uploads->store($contents, $author);
            if (!$this->selections->stage($recipeId, $author, $asset->id(), $expected)) {
                return $this->renderPage($recipeId, $author, $this->selection($recipeId, $author), 'editorial.cover_conflict', Response::HTTP_CONFLICT);
            }
        } catch (InvalidArgumentException) {
            return $this->renderPage($recipeId, $author, $this->selection($recipeId, $author), 'editorial.cover_invalid', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $error) {
            $this->logger->error('Editorial cover upload failed.', ['recipe_id' => $recipeId->value(), 'exception_class' => $error::class]);

            return $this->renderPage($recipeId, $author, $this->selection($recipeId, $author), 'editorial.cover_unavailable', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $this->addFlash('success', 'editorial.cover_uploaded');

        return $this->redirectToRoute('editorial_recipe_cover', ['id' => $recipeId->value()], Response::HTTP_SEE_OTHER);
    }

    private function expectedSelection(Request $request): ?RecipeCoverSelection
    {
        $current = $request->request->getString('expected_current');
        $pending = $request->request->getString('expected_pending');
        if (('' !== $current && !Uuid::isValid($current)) || ('' !== $pending && !Uuid::isValid($pending))) {
            return null;
        }

        return new RecipeCoverSelection('' === $current ? null : $current, '' === $pending ? null : $pending);
    }

    private function recipeId(string $id): RecipeId
    {
        try {
            return RecipeId::fromString($id);
        } catch (InvalidArgumentException) {
            throw new NotFoundHttpException();
        }
    }

    private function selection(RecipeId $recipeId, string $author): RecipeCoverSelection
    {
        return $this->selections->read($recipeId, $author) ?? throw new NotFoundHttpException();
    }

    private function ownedAsset(?string $id, string $author): ?MediaAsset
    {
        $asset = null === $id ? null : $this->assets->get($id);

        return $asset?->uploaderId() === $author ? $asset : null;
    }

    /** @return array{width:int,height:int}|null */
    private function previewDimensions(?MediaAsset $asset): ?array
    {
        $variant = $asset?->variants()['thumb'] ?? null;
        if ('ready' !== $asset?->status()->value || null === $variant || 'image/webp' !== $variant['mimeType']) {
            return null;
        }

        return ['width' => $variant['width'], 'height' => $variant['height']];
    }

    private function pendingStatus(RecipeCoverSelection $selection, ?MediaAsset $pending): ?string
    {
        if ('ready' === $pending?->status()->value && null === $this->previewDimensions($pending)) {
            return 'failed';
        }

        return $pending?->status()->value ?? (null === $selection->pendingId ? null : 'failed');
    }

    private function renderPage(RecipeId $recipeId, string $author, RecipeCoverSelection $selection, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        $current = $this->ownedAsset($selection->currentId, $author);
        $pending = $this->ownedAsset($selection->pendingId, $author);

        return $this->render('editorial/cover.html.twig', [
            'recipe_id' => $recipeId->value(),
            'recipe_title' => $this->selections->title($recipeId, $author),
            'current_id' => $selection->currentId,
            'pending_id' => $selection->pendingId,
            'current_preview' => $this->previewDimensions($current),
            'pending_status' => $this->pendingStatus($selection, $pending),
            'pending_preview' => $this->previewDimensions($pending),
            'error' => $error,
        ], new Response('', $status, ['Cache-Control' => 'private, no-store']));
    }
}
